<?php

namespace NotePress\Tests\PairedWork;

use function NotePress\PairedWork\{save_work, read_work};

$theme = wp_get_theme();
verify(wp_get_environment_type() === 'local' && $theme->get_stylesheet() === 'twentytwentyfive' &&
    !\WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles($theme) &&
    hash_file('sha256', (new \ReflectionFunction('NotePress\HttpPreview\document'))->getFileName()) ===
        hash_file('sha256', dirname(__DIR__) . '/notepress/http-preview.php'),
    'fresh_untouched_twenty_twenty_five_and_installed_candidate');

verify(wp_update_post(['ID' => $images['work'], 'post_excerpt' => 'TESTONLY <em>approved caption</em>']) === $images['work'],
    'set_verified_fixture_caption');
verify(wp_update_post(['ID' => $post_id, 'post_status' => 'publish']) === $post_id, 'synthetic_public_post');
$adopt = $request_for($post_id, 'theme-adopt');
$adopt['content']['title'] = 'TESTONLY working title';
$adopt['expected_content_digest'] = \NotePress\Content\prepare($site, $post_id, $adopt['content'])['content_digest'];
$accepted = save_work($adopt);
verify(!is_wp_error($accepted), 'save_theme_fixture');
$current = read_work($site, $post_id);
$binding = ['schema' => 'np-preview-request-v1', 'site' => $site, 'actor' => $actors['owner'], 'post' => $post_id,
    'writer_epoch' => $accepted['writer_epoch'], 'revision' => $accepted['revision'], 'work_operation' => $accepted['operation_id'],
    'base' => $current['current']['fingerprint'], 'content_digest' => $accepted['content_digest']];
$before = $state();

$credentials = static function ($user) {
    wp_set_current_user($user);
    $expiration = time() + 300;
    $token = \WP_Session_Tokens::get_instance($user)->create($expiration);
    $logged_in = wp_generate_auth_cookie($user, $expiration, 'logged_in', $token);
    $_COOKIE[LOGGED_IN_COOKIE] = $logged_in;
    return ['Cookie' => AUTH_COOKIE . '=' . wp_generate_auth_cookie($user, $expiration, 'auth', $token) . '; ' .
        LOGGED_IN_COOKIE . '=' . $logged_in, 'X-WP-Nonce' => wp_create_nonce('wp_rest')];
};
$author = $credentials($actors['owner']);
$other = $credentials($actors['other']);
wp_set_current_user($actors['owner']);
$http = static function ($url, $args = []) {
    $reply = wp_remote_request('http://127.0.0.1' . $url, $args + ['redirection' => 0, 'timeout' => 15]);
    verify(!is_wp_error($reply), 'loopback_http_transport');
    return $reply;
};
$public = static function () use ($http, $post_id) {
    $reply = $http('/?rest_route=/wp/v2/posts/' . $post_id);
    verify(wp_remote_retrieve_response_code($reply) === 200, 'public_article_readable');
    $content = json_decode(wp_remote_retrieve_body($reply), true, 64, JSON_THROW_ON_ERROR)['content']['rendered'];
    verify(str_contains($content, 'TESTONLY native body') && !str_contains($content, 'full source'), 'public_article_uses_native_body');
    return $content;
};
$public_before = $public();
$admin_page = $http('/wp-admin/edit.php?page=notepress-preview&post=' . $post_id, ['headers' => $author]);
$page = wp_remote_retrieve_body($admin_page);
verify(wp_remote_retrieve_response_code($admin_page) === 200 && str_contains($page, 'id="notepress-preview-theme"') &&
    str_contains($page, 'sandbox=""') && str_contains($page, 'id="notepress-author-publish" disabled'), 'author_page_preview_controls');
$request_preview = static function ($headers, $payload, $status, $use_theme = true) use ($http, $post_id) {
    $headers['Content-Type'] = 'application/json';
    if ($use_theme) {
        $headers['X-NotePress-Preview'] = 'theme';
    }
    $reply = $http('/?rest_route=/notepress/v1/posts/' . $post_id . '/preview', [
        'method' => 'POST', 'headers' => $headers, 'body' => wp_json_encode($payload),
    ]);
    verify(wp_remote_retrieve_response_code($reply) === $status &&
        str_contains(wp_remote_retrieve_header($reply, 'cache-control'), 'private') &&
        str_contains(wp_remote_retrieve_header($reply, 'cache-control'), 'no-store'), 'preview_http_status_and_private_no_store_' . $status);
    return json_decode(wp_remote_retrieve_body($reply), true, 64, JSON_THROW_ON_ERROR);
};
$built_in = $request_preview($author, $binding, 200, false);
$body_tag = '<body tabindex="0">';
$built_in_body = substr(strstr($built_in['document'], $body_tag), strlen($body_tag), -strlen('</body></html>'));
$application = \WP_Application_Passwords::create_new_application_password($actors['owner'], ['name' => $run]);
verify(!is_wp_error($application), 'synthetic_application_password');
$desktop = $request_preview(['Authorization' => 'Basic ' .
    base64_encode($run . '-owner:' . $application[0])], $binding, 200);
$stock = $request_preview($author, $binding, 200);
verify($desktop['display_mode'] === 'theme' && $desktop['document'] === $stock['document'] &&
    $desktop['preview']['claims']['html_hash'] === $built_in['preview']['claims']['html_hash'],
    'application_password_theme_uses_same_bound_render_and_original_receipt_html');
$stock_body = strstr($stock['document'], $body_tag);
verify($stock['document'] !== $built_in['document'] && !isset($built_in['display_notice']) &&
    str_contains($stock['display_notice'], '仅文章区') &&
    str_contains($stock['document'], '<h1 class="wp-block-post-title">TESTONLY working title</h1>') &&
    str_contains($stock['document'], 'wp-block-post-content alignfull is-layout-constrained') &&
    str_contains($stock['document'], '<figcaption class="wp-element-caption">TESTONLY approved caption</figcaption>') &&
    !str_contains($stock_body, 'wp-block-navigation') && !str_contains($stock_body, 'wp-block-template-part') &&
    !str_contains($stock['document'], 'TESTONLY native body'),
    'stock_twenty_twenty_five_uses_article_structure_without_peripheral_patterns: ' . ($stock['display_notice'] ?? '(missing notice)'));

wp_set_current_user(1);
verify(current_user_can('edit_theme_options'), 'fixture_theme_administrator');
$store = static function ($type, $slug, $body) use ($theme) {
    $id = wp_insert_post(wp_slash(['post_type' => $type, 'post_status' => 'publish', 'post_name' => $slug,
        'post_title' => 'TESTONLY ' . $slug, 'post_content' => $body]), true);
    verify(!is_wp_error($id) && !is_wp_error(wp_set_object_terms($id, $theme->get_stylesheet(), 'wp_theme')),
        'store_test_theme_definition');
    return $id;
};
$single = file_get_contents($theme->get_file_path('templates/single.html'));
$single = preg_replace('/<!-- wp:(?:pattern|post-featured-image|post-terms)\b[^>]*\/-->/', '', $single);
$single = str_replace(['"slug":"header"', '<!-- wp:template-part {"slug":"footer"} /-->'],
    ['"slug":"' . $run . '-header","tagName":"header"', ''], $single);
$template_id = $store('wp_template', 'single-post-' . get_post($post_id)->post_name, $single);
$part_id = $store('wp_template_part', $run . '-header', '<!-- wp:paragraph --><p>TESTONLY first header</p><!-- /wp:paragraph -->');
$style_json = static fn($color) => wp_json_encode(['version' => 3, 'isGlobalStylesUserThemeJSON' => true,
    'styles' => ['color' => ['text' => $color], 'css' => '.wp-site-blocks{display:none}']]);
$style_id = $store('wp_global_styles', 'wp-global-styles-twentytwentyfive', $style_json('#413259'));

$first = $request_preview($author, $binding, 200);
$image_url = $first['preview']['configuration']['image_urls'][0];
verify(str_contains($first['display_notice'], 'Twenty Twenty-Five') &&
    str_contains($first['document'], '<header class="wp-block-template-part">') &&
    str_contains($first['document'], 'TESTONLY first header') && str_contains($first['document'], '#413259') &&
    str_contains($first['document'], 'TESTONLY working title') && str_contains($first['document'], 'TESTONLY <strong>full source</strong>') &&
    str_contains($first['document'], '<div class="wp-block-post-content alignfull is-layout-constrained') &&
    str_contains($first['document'], '<figure class="wp-block-image"><img src="' . $image_url . '"') &&
    str_contains($first['document'], '<figcaption class="wp-element-caption">TESTONLY approved caption</figcaption>') &&
    !str_contains($first['document'], 'display:none') && !str_contains($first['document'], 'TESTONLY native body'),
    'customized_stock_theme_uses_real_single_layout_global_styles_and_verified_work: ' . $first['display_notice']);

verify(wp_update_post(['ID' => $part_id, 'post_content' =>
    '<!-- wp:paragraph --><p>TESTONLY updated header</p><!-- /wp:paragraph -->']) === $part_id, 'change_only_template_part');
verify(wp_update_post(wp_slash(['ID' => $style_id, 'post_content' => $style_json('#206151')])) === $style_id, 'change_global_styles');
$updated = $request_preview($author, $binding, 200);
verify(str_contains($updated['document'], 'TESTONLY updated header') && str_contains($updated['document'], '#206151') &&
    !str_contains($updated['document'], 'TESTONLY first header') && !str_contains($updated['document'], '#413259') &&
    $updated['document'] !== $first['document'], 'manual_repeat_reads_changed_part_and_styles');
verify(wp_update_post(['ID' => $template_id, 'post_content' => $single . '<!-- wp:shortcode -->[testonly]<!-- /wp:shortcode -->']) ===
    $template_id, 'add_unsupported_structure');
$fallback = $request_preview($author, $binding, 200);
verify(str_contains($fallback['display_notice'], 'core/shortcode') && $fallback['document'] === $built_in['document'],
    'unsupported_structure_returns_same_builtin_document');

$stale = $binding;
$stale['revision']++;
verify(!isset($request_preview($author, $stale, 409)['document']), 'stale_work_has_no_document');
$invalid_nonce = $author;
$invalid_nonce['X-WP-Nonce'] = 'invalid';
verify(!isset($request_preview($invalid_nonce, $binding, 403)['document']), 'bad_nonce_has_no_document');
$other_binding = $binding;
$other_binding['actor'] = $actors['other'];
verify(!isset($request_preview($other, $other_binding, 403)['document']), 'another_author_has_no_document');
wp_set_current_user($actors['owner']);
foreach ([$stock, $first, $updated, $fallback] as $result) {
    $receipt = \NotePress\Preview\verify($binding, $result['preview']['receipt']);
    verify(!is_wp_error($receipt) && $receipt['write_authorized'] === false && $result['write_authorized'] === false &&
        $result['preview']['claims']['html_hash'] === $built_in['preview']['claims']['html_hash'] &&
        $result['preview']['claims']['content_digest'] === $binding['content_digest'], 'theme_result_is_independent_from_receipt');
}
verify($public() === $public_before, 'public_http_body_unchanged');
verify($state() === $before, 'selected_fixture_rows_and_files_unchanged');
verify(\NotePress\Storage\encode(read_work($site, $post_id)) === \NotePress\Storage\encode($current),
    'reviewed_work_identity_and_content_unchanged');

if (wp_get_theme('Wh0-0_theme')->exists()) {
    try {
        switch_theme('Wh0-0_theme');
        $classic = $request_preview($author, $binding, 200);
        verify($classic['display_mode'] === 'theme' && str_contains($classic['display_notice'], '活动经典主题预览') &&
            str_contains($classic['document'], '<header class="reading-heading"><h1 class="article-title">TESTONLY working title</h1>') &&
            !str_contains($classic['document'], 'TESTONLY approved caption') &&
            str_contains($classic['document'], '<div class="article-body">' . $built_in_body . '</div>') &&
            !str_contains($classic['document'], 'TESTONLY native body') &&
            $classic['preview']['claims']['html_hash'] === $built_in['preview']['claims']['html_hash'] &&
            $classic['preview']['configuration'] === $built_in['preview']['configuration'] &&
            $classic['write_authorized'] === false, 'classic_article_uses_original_review_scope: ' . $classic['display_notice']);
        $alternate = wp_get_theme()->get_stylesheet_directory() . '/single-post.php';
        verify(!file_exists($alternate) && file_put_contents($alternate, '<?php throw new RuntimeException("TESTONLY");') !== false,
            'create_isolated_classic_alternative');
        try {
            $custom = $request_preview($author, $binding, 200);
        } finally {
            unlink($alternate);
        }
        verify($custom['display_mode'] === 'builtin' && str_contains($custom['display_notice'], '未经核对') &&
            $custom['document'] === $built_in['document'], 'classic_custom_template_uses_builtin');
    } finally {
        switch_theme('twentytwentyfive');
    }
    verify($public() === $public_before && $state() === $before, 'classic_public_and_reviewed_work_unchanged');
    echo "TESTONLY classic projection and fallback passed\n";
}
echo wp_json_encode(['TESTONLY' => true, 'status' => 'passed', 'wordpress' => $GLOBALS['wp_version'], 'php' => PHP_VERSION,
    'theme' => $theme->get('Name'), 'theme_version' => $theme->get('Version'), 'post' => $post_id,
    'revision' => $binding['revision'], 'content_digest' => $binding['content_digest'],
    'html_hash' => $built_in['preview']['claims']['html_hash'], 'public_hash' => hash('sha256', $public_before),
    'document_hashes' => array_map(static fn($result) => hash('sha256', $result['document']), [$stock, $first, $updated, $fallback]),
    'readback' => ['stock Twenty Twenty-Five article area without peripheral patterns', 'TESTONLY first header #413259',
        'TESTONLY updated header #206151', 'core/shortcode fallback',
        'verified title, article column, PNG, caption, private/no-store, sandbox, stale/nonce/author refusals and unchanged public/work state']],
    JSON_UNESCAPED_UNICODE) . "\n";
