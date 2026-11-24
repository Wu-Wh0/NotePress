<?php

namespace NotePress\HttpPreview;

use NotePress\Storage\Failure;
use function NotePress\PairedWork\{checked, keys_equal};

defined('ABSPATH') || exit;

$notepress_preview_application_actor = 0;
$notepress_preview_primary_request = null;

const ROUTES = [
    'work' => ['GET' => 'read_work', 'PUT' => 'write_work'],
    'preview' => ['POST' => 'preview'],
    'prepare' => ['POST' => 'prepare_work'],
    'adopt' => ['POST' => 'write_work'],
    'reconcile' => ['POST' => 'write_work'],
    'release' => ['POST' => 'write_work'],
    'publish' => ['POST' => 'write_work'],
    'media' => ['POST' => 'upload_media'],
    'media-abandon' => ['POST' => 'abandon_media'],
    'operation-end' => ['POST' => 'end_operation'],
    'operation-status' => ['GET' => 'operation_status'],
];

function selected_route($route) {
    return is_string($route) &&
        preg_match('~\A/notepress/v1/(?:posts/?|posts/[1-9][0-9]*/(?:work|preview|prepare|adopt|reconcile|release|publish|media|media-abandon|operation-end|operation-status)/?|posts/[1-9][0-9]*/operations/[A-Za-z0-9._:-]{1,64}/?|operations/[A-Za-z0-9._:-]{1,64}/?)\z~i', $route);
}

function no_store() {
    if (!headers_sent()) {
        header('Cache-Control: private, no-store, max-age=0');
        header('Pragma: no-cache');
    }
}

function permission($request) {
    global $wp, $wp_rest_auth_cookie, $notepress_preview_application_actor, $notepress_preview_primary_request;
    $authenticated = \NotePress\authenticate();
    if (is_wp_error($authenticated)) {
        return $authenticated;
    }
    if (!is_ssl() && wp_get_environment_type() !== 'local') {
        return new \WP_Error('notepress_http_transport', 'HTTPS is required outside a local WordPress environment.', ['status' => 503]);
    }
    $route = $request->get_url_params();
    $post_id = (int) ($route['id'] ?? 0);
    $operation = basename($request->get_route());
    $create = $request->get_route() === '/notepress/v1/posts' && $request->get_method() === 'POST' && $route === [];
    $creation_result = $request->get_method() === 'GET' && count($route) === 1 &&
        is_string($route['operation_id'] ?? null) &&
        preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $route['operation_id']) &&
        $request->get_route() === '/notepress/v1/operations/' . $route['operation_id'];
    $selected = isset(ROUTES[$operation][$request->get_method()]) &&
        (string) $post_id === ($route['id'] ?? null) &&
        $request->get_route() === '/notepress/v1/posts/' . $post_id . '/' . $operation;
    if (in_array($operation, ['operation-end', 'operation-status'], true) &&
        (!keys_equal($route, ['id']) || $post_id < 1 || $post_id > 9007199254740991)) {
        $selected = false;
    }
    $allowed_query = $selected && $operation === 'operation-status' ?
        ['rest_route', 'operation_id', 'request_hash', 'action'] :
        ($creation_result ? ['rest_route', 'request_hash'] : ['rest_route']);
    if ((!$create && !$creation_result && !$selected) ||
        $notepress_preview_primary_request !== $request ||
        ($wp->query_vars['rest_route'] ?? null) !== $request->get_route() ||
        ($_SERVER['REQUEST_METHOD'] ?? '') !== $request->get_method() ||
        isset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']) ||
        array_diff(array_keys($request->get_query_params()), $allowed_query) ||
        $request->get_body_params() || $request->get_file_params()) {
        return new \WP_Error('notepress_http_binding', 'A direct bound request is required.', ['status' => 400]);
    }
    $nonce = $request->get_header('X-WP-Nonce');
    if ($notepress_preview_application_actor !== get_current_user_id() &&
        ($wp_rest_auth_cookie !== true || !is_string($nonce) || !wp_verify_nonce($nonce, 'wp_rest'))) {
        return new \WP_Error('notepress_http_authentication', 'Core application-password or header-nonce authentication required.', ['status' => 403]);
    }
    if ($request->get_method() === 'GET' && $request->get_body() !== '') {
        return new \WP_Error('notepress_http_body', 'GET requests must have no body.', ['status' => 400]);
    }
    return true;
}

function read_work($request) {
    return \NotePress\PairedWork\read_work(\NotePress\site_binding()['id'],
        (int) $request->get_url_params()['id']);
}

function end_operation($request) {
    try {
        return \NotePress\PairedWork\end_operation(work_input($request));
    } catch (\Throwable $failure) {
        return \NotePress\Storage\error($failure);
    }
}

function operation_status($request) {
    $query = $request->get_query_params();
    return \NotePress\PairedWork\read_terminal([
        'schema' => 'np-operation-end-request-v1', 'site' => \NotePress\site_binding()['id'],
        'actor' => get_current_user_id(), 'post' => (int) $request->get_url_params()['id'],
        'action' => $query['action'] ?? null, 'operation_id' => $query['operation_id'] ?? null,
        'request_hash' => $query['request_hash'] ?? null,
    ]);
}

function create_draft($request) {
    try {
        if (($request->get_content_type()['value'] ?? '') !== 'application/json') {
            throw new Failure('http_json_required', 400);
        }
        return \NotePress\Drafts\create($request->get_json_params());
    } catch (\Throwable $failure) {
        return \NotePress\Storage\error($failure);
    }
}

function read_created_operation($request) {
    return \NotePress\Drafts\read_operation(\NotePress\site_binding()['id'],
        $request->get_url_params()['operation_id'], $request->get_query_params()['request_hash'] ?? null);
}

function work_input($request) {
    if (($request->get_content_type()['value'] ?? '') !== 'application/json') {
        throw new Failure('http_json_required', 400);
    }
    $input = $request->get_json_params();
    if (!is_array($input) || ($input['site'] ?? null) !== \NotePress\site_binding()['id'] ||
        ($input['actor'] ?? null) !== get_current_user_id() ||
        ($input['post'] ?? null) !== (int) $request->get_url_params()['id']) {
        throw new Failure('binding_forbidden', 403);
    }
    return $input;
}

function upload_media($request) {
    try {
        return \NotePress\MediaUpload\execute(work_input($request));
    } catch (\Throwable $failure) {
        return \NotePress\Storage\error($failure);
    }
}

function abandon_media($request) {
    try {
        return \NotePress\MediaUpload\execute(work_input($request), true);
    } catch (\Throwable $failure) {
        return \NotePress\Storage\error($failure);
    }
}

function prepare_work($request) {
    try {
        $input = work_input($request);
        if (!keys_equal($input, ['action', 'actor', 'base', 'content', 'expected_epoch', 'expected_revision',
                'operation_id', 'post', 'schema', 'site']) ||
            $input['schema'] !== 'np-work-prepare-request-v1' ||
            !in_array($input['action'], ['adopt-work', 'save-work', 'reconcile-work'], true)) {
            throw new Failure('http_prepare_invalid', 422);
        }
        $input['schema'] = 'np-work-request-v1';
        $input['expected_content_digest'] = 'np-content-v2:sha256:' . str_repeat('0', 64);
        \NotePress\PairedWork\request_hash($input);
        $current = checked(\NotePress\PairedWork\read_work($input['site'], $input['post']));
        if ($current['authority']['writer_epoch'] !== $input['expected_epoch'] ||
            $current['authority']['revision'] !== $input['expected_revision']) {
            throw new Failure('preparation_state_conflict', 409);
        }
        $active = $current['authority']['state'] === 'active';
        if (($active && $input['action'] === 'adopt-work') || (!$active && $input['action'] !== 'adopt-work')) {
            throw new Failure('adoption_required', 409);
        }
        if ($current['current']['fingerprint'] !== $input['base'] ||
            ($input['action'] === 'save-work' && $current['comparison'] !== 'matches')) {
            throw new Failure('base_conflict', 409);
        }
        if ($input['action'] === 'reconcile-work' && $current['comparison'] !== 'changed') {
            throw new Failure('reconciliation_not_required', 409);
        }
        $prepared = checked(\NotePress\Content\prepare($input['site'], $input['post'], $input['content']));
        $again = checked(\NotePress\PairedWork\read_work($input['site'], $input['post']));
        $fresh = checked(\NotePress\Content\prepare($input['site'], $input['post'], $input['content']));
        if (\NotePress\Storage\encode($current) !== \NotePress\Storage\encode($again) ||
            \NotePress\Storage\encode($prepared) !== \NotePress\Storage\encode($fresh)) {
            throw new Failure('preparation_unstable', 409);
        }
        $input['expected_content_digest'] = $prepared['content_digest'];
        return ['schema' => 'np-work-preparation-v1', 'request' => $input,
            'request_hash' => \NotePress\PairedWork\request_hash($input), 'write_authorized' => false];
    } catch (\Throwable $failure) {
        return $failure instanceof \NotePress\PairedWork\ValidationFailure ?
            $failure->error : \NotePress\Storage\error($failure);
    }
}

function write_work($request) {
    try {
        $input = work_input($request);
        $action = ['work' => 'save-work', 'adopt' => 'adopt-work', 'reconcile' => 'reconcile-work',
            'release' => 'release-work', 'publish' => 'publish-work'][basename($request->get_route())] ?? null;
        $schema = $action === 'publish-work' ? 'np-qualified-publication-request-v1' : 'np-work-request-v1';
        if (($input['action'] ?? null) !== $action || ($input['schema'] ?? null) !== $schema) {
            throw new Failure('http_action', 422);
        }
        return \NotePress\PairedWork\save_work($input, true);
    } catch (\Throwable $failure) {
        return \NotePress\Storage\error($failure);
    }
}

final class ThemePreviewUnavailable extends \RuntimeException {}

function theme_template($theme, $slug, $part = false) {
    global $wpdb;
    if (!preg_match('/\A[a-z0-9_%\-]{1,180}\z/D', $slug)) {
        throw new ThemePreviewUnavailable('模板名称不受支持。');
    }
    $type = $part ? 'wp_template_part' : 'wp_template';
    $limit = 65536;
    $stored = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT p.ID, LEFT(CAST(p.post_content AS BINARY), %d) AS content FROM {$wpdb->posts} p
        JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
        JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
        JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
        WHERE p.post_name = %s AND p.post_type = %s AND p.post_status = 'publish' AND p.post_password = ''
        AND tt.taxonomy = 'wp_theme' AND BINARY t.name = %s LIMIT 2",
        $limit + 1, $slug, $type, $theme->get_stylesheet()
    ), 1);
    if ($wpdb->last_error || count($stored) > 1) {
        throw new ThemePreviewUnavailable('无法确定活动模板。');
    }
    if ($stored) {
        $source = $stored[0];
    } else {
        $source = null;
        $directories = $part ? ['parts', 'block-template-parts'] : ['templates', 'block-templates'];
        foreach (array_unique([$theme->get_stylesheet_directory(), $theme->get_template_directory()]) as $root) {
            foreach ($directories as $directory) {
                $path = realpath($root . '/' . $directory . '/' . $slug . '.html');
                if ($path === false) {
                    continue;
                }
                $root_path = realpath($root);
                if ($root_path === false || !str_starts_with($path, $root_path . DIRECTORY_SEPARATOR) ||
                    !is_file($path) || !is_readable($path)) {
                    throw new ThemePreviewUnavailable('无法读取活动模板。');
                }
                $source = file_get_contents($path, false, null, 0, $limit + 1);
                break 2;
            }
        }
    }
    if ($source !== null && (!is_string($source) || strlen($source) > $limit)) {
        throw new ThemePreviewUnavailable('模板超出预览限制。');
    }
    return $source;
}

function theme_styles_data($data) {
    unset($data['css'], $data['backgroundImage']);
    foreach ($data as &$value) {
        if (is_array($value)) {
            $value = theme_styles_data($value);
        }
    }
    return $data;
}

function theme_css_allowed($css) {
    return !str_contains($css, '<') && !str_contains($css, '\\') &&
        !preg_match('/@import|(?:url|src|image(?:-set)?)\s*\(/i', $css);
}

function theme_attributes($name, $attrs) {
    $classes = [$name];
    foreach (['className', 'align', 'fontSize', 'textAlign', 'textColor', 'backgroundColor'] as $key) {
        if (!isset($attrs[$key]) || !is_string($attrs[$key]) ||
            !preg_match('/\A[a-zA-Z0-9_\- ]{1,160}\z/D', $attrs[$key])) {
            continue;
        }
        $value = $attrs[$key];
        $classes[] = match ($key) {
            'className' => $value, 'align' => 'align' . $value,
            'fontSize' => "has-$value-font-size", 'textAlign' => "has-text-align-$value",
            'textColor' => "has-text-color has-$value-color", 'backgroundColor' => "has-background has-$value-background-color",
        };
    }
    $layout = $attrs['layout']['type'] ?? '';
    $inline = '';
    if (in_array($layout, ['constrained', 'flow', 'flex'], true)) {
        $classes[] = 'is-layout-' . $layout;
        $classes[] = $name . '-is-layout-' . $layout;
        if ($layout === 'flex' && ($attrs['layout']['orientation'] ?? '') === 'vertical') {
            $inline .= 'flex-direction:column;';
        }
        $justify = $attrs['layout']['justifyContent'] ?? '';
        if ($layout === 'flex' && in_array($justify, ['left', 'right', 'center', 'space-between'], true)) {
            $inline .= 'justify-content:' . $justify . ';';
        }
    }
    $style = $attrs['style'] ?? [];
    if (is_array($style) && $style) {
        $safe = theme_styles_data($style);
        $compiled = wp_style_engine_get_styles($safe)['css'] ?? '';
        if (theme_css_allowed($compiled)) {
            $inline .= safecss_filter_attr($compiled);
        }
    }
    return ' class="' . esc_attr(implode(' ', $classes)) . '"' .
        ($inline === '' ? '' : ' style="' . esc_attr($inline) . '"');
}

function theme_omits_stock_block($theme, $name, $attrs, $parts) {
    if ($theme->get_stylesheet() !== 'twentytwentyfive') {
        return false;
    }
    if (!$parts && in_array($name, ['core/post-featured-image', 'core/post-terms'], true)) {
        return true;
    }
    if ($name !== 'core/pattern') {
        return false;
    }
    $slug = $attrs['slug'] ?? '';
    if (!$parts) {
        return in_array($slug, ['twentytwentyfive/hidden-written-by', 'twentytwentyfive/post-navigation',
            'twentytwentyfive/comments', 'twentytwentyfive/more-posts'], true);
    }
    return $parts === ['header'] && $slug === 'twentytwentyfive/header' ||
        $parts === ['footer'] && $slug === 'twentytwentyfive/footer';
}

function theme_blocks($blocks, $theme, $article, &$budget, $depth = 0, $parts = []) {
    if ($depth > 16) {
        throw new ThemePreviewUnavailable('模板嵌套过深。');
    }
    $html = '';
    foreach ($blocks as $block) {
        if (++$budget['blocks'] > 256) {
            throw new ThemePreviewUnavailable('模板区块过多。');
        }
        $name = $block['blockName'];
        $attrs = $block['attrs'] ?? [];
        $inner = $block['innerBlocks'];
        if ($name === null && trim($block['innerHTML']) === '') {
            continue;
        }
        if (!empty($attrs['metadata']['bindings'])) {
            throw new ThemePreviewUnavailable('模板使用了动态数据绑定。');
        }
        if (!$inner && trim($block['innerHTML']) === '' && theme_omits_stock_block($theme, $name, $attrs, $parts)) {
            $budget['omitted']++;
            continue;
        }
        if ($name === 'core/template-part' && !$inner && trim($block['innerHTML']) === '') {
            $slug = $attrs['slug'] ?? '';
            if (!is_string($slug) || !is_string($attrs['theme'] ?? '') ||
                (isset($attrs['theme']) && $attrs['theme'] !== $theme->get_stylesheet()) ||
                count($parts) >= 4 || in_array($slug, $parts, true)) {
                throw new ThemePreviewUnavailable('模板部件引用不受支持。');
            }
            $source = theme_template($theme, $slug, true);
            if ($source === null) {
                throw new ThemePreviewUnavailable('缺少模板部件。');
            }
            $budget['bytes'] += strlen($source);
            if ($budget['bytes'] > 262144) {
                throw new ThemePreviewUnavailable('模板超出预览限制。');
            }
            $tag = $attrs['tagName'] ?? 'div';
            if (!in_array($tag, ['div', 'header', 'footer', 'section', 'aside'], true)) {
                throw new ThemePreviewUnavailable('模板部件结构不受支持。');
            }
            $before = $budget['omitted'];
            $children = theme_blocks((new \WP_Block_Parser())->parse($source), $theme, $article, $budget, $depth + 1, [...$parts, $slug]);
            if ($children !== '' || $before === $budget['omitted']) {
                $html .= '<' . $tag . ' class="wp-block-template-part">' . $children . '</' . $tag . '>';
            }
            continue;
        }
        if (in_array($name, ['core/group', 'core/columns', 'core/column'], true)) {
            $tag = $attrs['tagName'] ?? 'div';
            if (!in_array($tag, ['div', 'main', 'article', 'section', 'header', 'footer', 'aside'], true) ||
                !preg_match('~\A\s*<' . $tag . '(?:\s[^<>]*)?>\s*</' . $tag . '>\s*\z~iD', $block['innerHTML'])) {
                throw new ThemePreviewUnavailable('模板容器结构不受支持。');
            }
            $before = $budget['omitted'];
            $children = theme_blocks($inner, $theme, $article, $budget, $depth + 1, $parts);
            if ($children !== '' || $before === $budget['omitted']) {
                $html .= '<' . $tag . theme_attributes('wp-block-' . substr($name, 5), $attrs) . '>' . $children . '</' . $tag . '>';
            }
            continue;
        }
        if (in_array($name, ['core/post-title', 'core/post-content'], true) && !$inner &&
            trim($block['innerHTML']) === '' && !$parts) {
            if ($name === 'core/post-title') {
                if (++$budget['titles'] > 1) {
                    throw new ThemePreviewUnavailable('单篇模板包含多个标题区块。');
                }
                $level = $attrs['level'] ?? 2;
                $tag = 'h' . (in_array($level, [1, 2, 3, 4, 5, 6], true) ? $level : 2);
                $html .= '<' . $tag . theme_attributes('wp-block-post-title', $attrs) . '>' .
                    esc_html($article['title']) . '</' . $tag . '>';
            } else {
                if (++$budget['bodies'] > 1) {
                    throw new ThemePreviewUnavailable('单篇模板包含多个正文区块。');
                }
                $html .= '<div' . theme_attributes('wp-block-post-content', $attrs) . '>' . $article['body'] . '</div>';
            }
            continue;
        }
        if (in_array($name, ['core/paragraph', 'core/heading'], true) && !$inner &&
            preg_match('~\A\s*<(p|h[1-6])(?:\s[^<>]*)?>(.*)</\1>\s*\z~isD', $block['innerHTML'], $text) &&
            !preg_match('/\[(?!\[)[\/a-zA-Z]/', $text[2])) {
            $inlines = array_fill_keys(['strong', 'em', 'b', 'i', 'code', 'br', 's', 'a', 'span', 'sup', 'sub'], []);
            if (wp_kses($text[2], ['a' => ['href' => true]] + $inlines) === $text[2]) {
                $tag = strtolower($text[1]);
                $html .= '<' . $tag . theme_attributes('wp-block-' . substr($name, 5), $attrs) . '>' .
                    wp_kses($text[2], $inlines) . '</' . $tag . '>';
                continue;
            }
        }
        $label = is_string($name) && preg_match('~\A[a-z0-9/_-]{1,80}\z~D', $name) ? "（{$name}）" : '';
        throw new ThemePreviewUnavailable("模板包含不支持的区块或结构{$label}。");
    }
    return $html;
}

function classic_theme_document($body, $content, $post_id, $theme) {
    if ($theme->get_stylesheet() !== 'Wh0-0_theme' || $theme->get_template() !== 'Wh0-0_theme' ||
        $theme->get('Version') !== '0.2.0') {
        throw new ThemePreviewUnavailable('活动经典主题没有受支持的文章区。');
    }
    $root = realpath($theme->get_stylesheet_directory());
    $slug = get_post_field('post_name', $post_id, 'raw');
    $decoded_slug = urldecode($slug);
    if ($root === false || get_page_template_slug($post_id) || file_exists($root . '/single-post.php') ||
        ($slug !== '' && (!preg_match('/\A[a-z0-9_%\-]+\z/D', $slug) ||
            strpbrk($decoded_slug, "/\\") !== false || str_contains($decoded_slug, "\0") ||
            file_exists($root . '/single-post-' . $slug . '.php') ||
            file_exists($root . '/single-post-' . $decoded_slug . '.php')))) {
        throw new ThemePreviewUnavailable('文章使用了未经核对的经典主题模板。');
    }
    $reference = [
        'single.php' => '43ac503f3c40cbd7eb82025e4ced37b63edf3af3c901e6e50e1821f98f2851af',
        'assets/shared.css' => '58d95c6538b9a64ff4058ead963a712f79b3b41de1292ca2f0f52f3a54b00e4d',
        'assets/reading.css' => 'fa8ad96aa581cb259417a35554d4718321322bd32b829c16d375787670aa5f6b',
        'wordpress-reading.css' => 'a70df58d899f4701a372197a15f15d4749e79d8917e5ad3b84da6e5f697852f1',
    ];
    foreach ($reference as $file => $digest) {
        $path = realpath($root . '/' . $file);
        if ($path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) ||
            !is_file($path) || !is_readable($path) || filesize($path) > 65536 ||
            hash_file('sha256', $path) !== $digest) {
            throw new ThemePreviewUnavailable('经典主题的文章模板或样式与已核对版本不一致。');
        }
    }
    $css = file_get_contents(__DIR__ . '/classic-preview.css', false, null, 0, 8193);
    $html = '<main class="np-classic"><article><header class="reading-heading"><h1 class="article-title">' .
        esc_html($content->title) . '</h1></header><div class="article-body">' .
        $body . '</div></article></main>';
    if (!is_string($css) || $css === '' || strlen($css) > 8192 || !theme_css_allowed($css) || strlen($html) > 1700000) {
        throw new ThemePreviewUnavailable('经典主题样式或预览尺寸超出支持范围。');
    }
    return [$html, $css, '活动经典主题预览 · Wh0-0_theme（仅文章区）'];
}

function theme_document($body, $content, $post_id) {
    $theme = wp_get_theme();
    if (!$theme->exists()) {
        throw new ThemePreviewUnavailable('无法读取活动主题。');
    }
    if (!$theme->is_block_theme()) {
        return classic_theme_document($body, $content, $post_id, $theme);
    }
    $assigned = get_page_template_slug($post_id);
    $slug = get_post_field('post_name', $post_id, 'raw');
    $candidates = $assigned ? [$assigned] :
        array_filter([$slug === '' ? null : 'single-post-' . $slug, 'single-post', 'single', 'singular']);
    $source = null;
    foreach ($candidates as $candidate) {
        $source = theme_template($theme, $candidate);
        if ($source !== null) {
            break;
        }
    }
    if ($source === null) {
        throw new ThemePreviewUnavailable('缺少可用的单篇模板。');
    }
    $body = theme_figures($body, $content);
    $budget = ['blocks' => 0, 'titles' => 0, 'bodies' => 0, 'omitted' => 0, 'bytes' => strlen($source)];
    $html = theme_blocks((new \WP_Block_Parser())->parse($source), $theme,
        ['title' => $content->title, 'body' => $body], $budget);
    if ($budget['titles'] !== 1 || $budget['bodies'] !== 1) {
        throw new ThemePreviewUnavailable('单篇模板需要一个文章标题和一个正文区块。');
    }
    $data = \WP_Theme_JSON_Resolver::get_merged_data()->get_raw_data();
    $styles = new \WP_Theme_JSON(theme_styles_data($data));
    $css = $styles->get_stylesheet(['variables', 'styles', 'presets'], ['default', 'theme', 'custom']);
    if (strlen($css) > 262144 || strlen($html) > 1700000 || !theme_css_allowed($css)) {
        throw new ThemePreviewUnavailable('主题样式或预览尺寸超出支持范围。');
    }
    $css .= '.wp-block-post-content img,.wp-block-image img{max-width:100%;height:auto}' .
        '.wp-block-image{margin-inline:0}.wp-block-columns{display:flex;gap:var(--wp--style--block-gap,1em);flex-wrap:wrap}' .
        '.wp-block-column{min-width:0;flex:1}';
    return ['<div class="wp-site-blocks">' . $html . '</div>', $css,
        '活动区块主题预览 · ' . $theme->get('Name') . ($budget['omitted'] ? '（仅文章区，已略过站点外围区块）' : '')];
}

function theme_figures($body, $content) {
    $captions = [];
    foreach ($content->media as $media) {
        if (trim($media->caption) !== '') {
            $captions[$media->source->url] = mb_strcut(wp_strip_all_tags($media->caption), 0, 2048, 'UTF-8');
        }
    }
    $caption_bytes = 0;
    return preg_replace_callback('~<p>(<img\b[^<>]*>)</p>~i', static function ($match) use ($captions, &$caption_bytes) {
        $image = new \WP_HTML_Tag_Processor($match[1]);
        $image->next_tag('IMG');
        $caption = esc_html($captions[$image->get_attribute('src')] ?? '');
        $caption_bytes += strlen($caption);
        if ($caption_bytes > 262144) {
            throw new ThemePreviewUnavailable('图注超出预览限制。');
        }
        return '<figure class="wp-block-image">' . $match[1] .
            ($caption === '' ? '' : '<figcaption class="wp-element-caption">' . $caption . '</figcaption>') .
            '</figure>';
    }, $body);
}

function document($preview, $theme_content = null, &$display_notice = null, &$display_mode = null) {
    $configuration = $preview['configuration'];
    if (!keys_equal($configuration, ['assets', 'connections', 'frames', 'image_urls', 'math', 'navigation', 'schema', 'scripts']) ||
        $configuration['schema'] !== 'np-preview-display-v1' || $configuration['scripts'] !== 'none' ||
        $configuration['navigation'] !== 'disabled' || $configuration['frames'] !== 'none' ||
        $configuration['connections'] !== 'none' || $configuration['math'] !== 'mathml' ||
        $configuration['assets'] !== [] || !is_array($configuration['image_urls']) ||
        !array_is_list($configuration['image_urls']) ||
        hash('sha256', $preview['html']) !== $preview['claims']['html_hash'] ||
        hash('sha256', \NotePress\Storage\encode($configuration)) !== $preview['claims']['configuration_hash']) {
        throw new Failure('preview_display_unavailable', 409);
    }
    foreach ($configuration['image_urls'] as $url) {
        if (!is_string($url) || strlen($url) > 4096 ||
            !preg_match('#\Ahttps?://[a-zA-Z0-9.:\[\]-]+/[a-zA-Z0-9/._%~-]*\z#D', $url)) {
            throw new Failure('preview_image_policy_unavailable', 409);
        }
    }
    \NotePress\Snapshot\screen_html($preview['html']);
    $processor = new \WP_HTML_Tag_Processor($preview['html']);
    while ($processor->next_tag()) {
        $tag = $processor->get_tag();
        if ($tag === 'A') {
            foreach (['href', 'target', 'download', 'ping'] as $attribute) {
                $processor->remove_attribute($attribute);
            }
        }
        if ($tag === 'SOURCE' || $processor->get_attribute('srcset') !== null ||
            ($tag === 'IMG' && !in_array($processor->get_attribute('src'), $configuration['image_urls'], true))) {
            throw new Failure('preview_image_policy_unavailable', 409);
        }
    }
    $body = $processor->get_updated_html();
    $css = '';
    $display_mode = 'builtin';
    if ($theme_content !== null) {
        try {
            [$body, $css, $display_notice] = theme_document($body, $theme_content, $preview['claims']['post']);
            $display_mode = 'theme';
        } catch (ThemePreviewUnavailable $failure) {
            $display_notice = '内置预览。' . $failure->getMessage();
        } catch (\Throwable $failure) {
            $display_notice = '内置预览。暂时无法读取活动主题。';
        }
    }
    $images = $configuration['image_urls'] ? implode(' ', $configuration['image_urls']) : "'none'";
    $styles = $css === '' ? "'none'" : "'unsafe-inline'";
    $policy = "default-src 'none'; script-src 'none'; style-src $styles; img-src $images; " .
        "frame-src 'none'; connect-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'";
    return '<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="' .
        esc_attr($policy) . '"><meta name="referrer" content="no-referrer"><title>NotePress 预览</title>' .
        ($css === '' ? '' : '<style>' . $css . '</style>') . '</head><body tabindex="0">' . $body . '</body></html>';
}

function preview($request) {
    try {
        if (($request->get_content_type()['value'] ?? '') !== 'application/json') {
            throw new Failure('preview_json_required', 400);
        }
        $input = $request->get_json_params();
        \NotePress\Preview\validate_request($input);
        if ($input['site'] !== \NotePress\site_binding()['id'] || $input['actor'] !== get_current_user_id() ||
            $input['post'] !== (int) $request->get_url_params()['id']) {
            throw new Failure('binding_forbidden', 403);
        }
        $preview = checked(\NotePress\Preview\issue($input, $content));
        $theme = $request->get_header('X-NotePress-Preview') === 'theme';
        $document = document($preview, $theme ? $content : null, $notice, $mode);
        return ['schema' => 'np-http-preview-v1', 'preview' => $preview,
            'document_version' => 'np-preview-document-v1', 'document' => $document,
            'write_authorized' => false] + ($theme ? ['display_mode' => $mode, 'display_notice' => $notice] : []);
    } catch (\Throwable $failure) {
        return $failure instanceof \NotePress\PairedWork\ValidationFailure ?
            $failure->error : \NotePress\Storage\error($failure);
    }
}

function page() {
    $new = !array_key_exists('post', $_GET);
    $value = $_GET['post'] ?? '';
    $post_id = is_string($value) ? (int) $value : 0;
    $post = $post_id ? get_post($post_id) : null;
    if (!$new && (!$post || (string) $post_id !== $value || $post->post_type !== 'post' ||
        !in_array($post->post_status, ['draft', 'publish'], true) || $post->post_password !== '' ||
        (int) $post->post_author !== get_current_user_id() || !\NotePress\Guards\can_edit_post($post_id))) {
        echo '<div class="wrap"><h1>NotePress 写作</h1><p>请从自己的文章列表选择“NotePress 写作”。</p></div>';
        return;
    }
    if ($new && !current_user_can(get_post_type_object('post')->cap->create_posts)) {
        echo '<div class="wrap"><h1>NotePress 写作</h1><p>当前账号没有新建文章的权限。</p></div>';
        return;
    }
    wp_enqueue_script('notepress-preview', plugins_url('preview-viewer.js', __FILE__), [],
        substr(hash_file('sha256', __DIR__ . '/preview-viewer.js'), 0, 16), true);
    wp_add_inline_script('notepress-preview', 'const notePressPreview = ' . wp_json_encode([
        'rest' => rest_url('notepress/v1/'), 'nonce' => wp_create_nonce('wp_rest'),
        'site' => \NotePress\site_binding()['id'], 'actor' => get_current_user_id(), 'post' => $post_id,
        'canUpload' => current_user_can('upload_files'),
        'editor' => add_query_arg('page', 'notepress-preview', admin_url('edit.php')),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
    if ($new) {
        echo '<div class="wrap notepress-author"><h1>NotePress 写作</h1><h2>新建草稿</h2>' .
            '<p>只新建草稿，不会公开发布。创建后进入同一文章继续写作。</p>' .
            '<p><label for="notepress-draft-title">标题</label>' .
            '<input id="notepress-draft-title" type="text" class="large-text" disabled></p>' .
            '<p><button type="button" class="button button-primary" id="notepress-draft-create" disabled>新建草稿</button> ' .
            '<span id="notepress-draft-recovery" hidden><button type="button" class="button" ' .
            'id="notepress-draft-recover" disabled>核查上次新建</button></span> ' .
            '<span id="notepress-draft-next" hidden><button type="button" class="button" ' .
            'id="notepress-draft-another" disabled>另建草稿</button></span> ' .
            '<a id="notepress-draft-open" hidden>进入已确认的文章</a></p>' .
            '<p id="notepress-preview-status" role="status" aria-live="polite">正在检查新建记录。</p>' .
            '<p><a href="' . esc_url(admin_url('edit.php')) . '">返回文章列表</a></p></div>';
        return;
    }
    echo '<div class="wrap notepress-author" id="notepress-preview"><h1>NotePress 写作</h1><h2 id="notepress-preview-title">' .
        esc_html($post->post_title) . '</h2><p id="notepress-preview-excerpt"></p>' .
        '<p>编辑不会改变公开文章。保存工作稿后即可预览。</p>' .
        '<section id="notepress-work-preview" aria-labelledby="notepress-work-preview-heading">' .
        '<h2 id="notepress-work-preview-heading" tabindex="-1">WordPress 工作稿预览</h2>' .
        '<p class="notepress-author-actions"><button type="button" class="button" id="notepress-preview-check" disabled>检查并预览</button> ' .
        '<label class="notepress-preview-mode"><input type="checkbox" id="notepress-preview-theme"> 下次预览使用活动主题（取消勾选使用内置预览）</label></p>' .
        '<p role="status" aria-live="polite" id="notepress-preview-status">正在读取选中的文章…</p>' .
        '<iframe id="notepress-preview-frame" title="WordPress 工作稿预览" sandbox="" width="100%" height="640" hidden></iframe>' .
        '<button type="button" class="button" id="notepress-preview-open" aria-haspopup="dialog" hidden>阅读工作稿预览</button>' .
        '<dialog id="notepress-preview-reader" aria-labelledby="notepress-reader-heading">' .
        '<header><h3 id="notepress-reader-heading"></h3>' .
        '<form method="dialog"><button type="submit" class="button" autofocus>返回编辑</button></form></header>' .
        '<iframe id="notepress-reader-frame" title="WordPress 工作稿预览" sandbox="" tabindex="0"></iframe></dialog></section>' .
        '<fieldset id="notepress-editor" disabled><p><label for="notepress-author-title">标题</label>' .
        '<input id="notepress-author-title" class="large-text" type="text"></p>' .
        '<p><label for="notepress-author-excerpt">摘要</label>' .
        '<textarea id="notepress-author-excerpt" class="large-text" rows="3"></textarea></p>' .
        '<p><label for="notepress-author-markdown">Markdown 正文</label>' .
        '<textarea id="notepress-author-markdown" class="large-text code" rows="20"></textarea></p>' .
        '<p id="notepress-author-terms"></p></fieldset>' .
        '<h2>图片</h2><p class="notepress-author-actions"><label for="notepress-author-image">添加图片（PNG/JPEG，最多 5 MiB）</label> ' .
        '<input id="notepress-author-image" type="file" accept="image/png,image/jpeg" disabled> ' .
        '<button type="button" class="button" id="notepress-author-upload" disabled>上传并插入</button></p>' .
        (current_user_can('upload_files') ? '' : '<p class="description">当前账号没有上传图片的权限。</p>') .
        '<div id="notepress-author-image-recovery" hidden>' .
        '<p id="notepress-author-image-reference"></p>' .
        '<button type="button" class="button" id="notepress-author-insert" disabled>插入已上传图片</button> ' .
        '<button type="button" class="button" id="notepress-author-abandon" disabled>结束这次上传</button></div>' .
        '<h2>工作稿</h2><p class="notepress-author-actions"><button type="button" class="button" id="notepress-author-check">检查变化</button> ' .
        '<button type="button" class="button" id="notepress-author-load" disabled>使用服务器工作稿</button> ' .
        '<button type="button" class="button button-primary" id="notepress-author-save" disabled>保存工作稿</button> ' .
        '<a href="#notepress-work-preview-heading">前往工作稿预览</a></p>' .
        '<details id="notepress-comparison"><summary>查看输入、服务器工作稿与公开稿</summary>' .
        '<h3>当前输入</h3><pre id="notepress-comparison-local" style="white-space:pre-wrap;max-height:24em;overflow:auto"></pre>' .
        '<h3>服务器工作稿</h3><pre id="notepress-comparison-work" style="white-space:pre-wrap;max-height:24em;overflow:auto"></pre>' .
        '<h3>当前公开稿（原生 HTML，仅作文字对照）</h3>' .
        '<pre id="notepress-comparison-native" style="white-space:pre-wrap;max-height:24em;overflow:auto"></pre>' .
        '<p><label><input type="checkbox" id="notepress-author-confirm"> ' .
        '我已核对以上差异，确认以当前输入保存；公开稿有变化时，明确对账并保留历史。</label></p></details>' .
        '<details id="notepress-local-recovery" hidden><summary>刚才的页面输入（仅保留在此页）</summary>' .
        '<pre id="notepress-local-previous" style="white-space:pre-wrap;max-height:24em;overflow:auto"></pre>' .
        '<button type="button" class="button" id="notepress-author-restore">恢复刚才的页面输入</button></details>' .
        '<details><summary>恢复未确认操作</summary><p class="notepress-author-actions">' .
        '<button type="button" class="button" id="notepress-author-recover">核查未确认操作</button> ' .
        '<button type="button" class="button" id="notepress-author-retry" disabled>重试原操作</button></p></details>' .
        '<details><summary>解除管理</summary><p>保留服务器工作稿和历史，恢复原生编辑。未保存输入仍只在此页面。</p>' .
        '<button type="button" class="button" id="notepress-author-release" disabled>解除当前管理</button></details>' .
        '<h2>发布</h2><p>核对工作稿预览后，明确发布到原文章。</p>' .
        '<p class="notepress-author-actions"><button type="button" class="button button-primary" id="notepress-author-publish" disabled>发布到原文章</button> ' .
        '<a id="notepress-public-link" hidden>查看已核实的公开文章</a></p></div>';
}

function register_hooks() {
    add_action('application_password_did_authenticate', static function ($user) {
        global $notepress_preview_application_actor;
        $notepress_preview_application_actor = (int) $user->ID;
    });
    add_filter('rest_pre_dispatch', static function ($result, $server, $request) {
        global $notepress_preview_primary_request;
        if ($notepress_preview_primary_request === null) {
            $notepress_preview_primary_request = $request;
        }
        $operation = basename($request->get_route());
        $large = ($request->get_method() === 'PUT' && $operation === 'work') ||
            ($request->get_method() === 'POST' && in_array($operation, ['prepare', 'adopt', 'reconcile'], true));
        $limit = $large ? 2097152 : ($operation === 'media' ? 7000000 : ($operation === 'publish' ? 16384 : 8192));
        if (selected_route($request->get_route()) && strlen($request->get_body()) > $limit) {
            return new \WP_Error('notepress_http_limit', 'Request exceeds the operation input limit.', ['status' => 413]);
        }
        return $result;
    }, PHP_INT_MIN, 3);
    add_action('rest_api_init', static function () {
        global $wp;
        if (selected_route($wp->query_vars['rest_route'] ?? null)) {
            no_store();
        }
        register_rest_route('notepress/v1', '/posts', [
            'methods' => 'POST', 'callback' => __NAMESPACE__ . '\\create_draft',
            'permission_callback' => __NAMESPACE__ . '\\permission',
        ]);
        register_rest_route('notepress/v1', '/operations/(?P<operation_id>[A-Za-z0-9._:-]{1,64})', [
            'methods' => 'GET', 'callback' => __NAMESPACE__ . '\\read_created_operation',
            'permission_callback' => __NAMESPACE__ . '\\permission',
        ]);
        foreach (ROUTES as $route => $methods) {
            foreach ($methods as $method => $callback) {
                register_rest_route('notepress/v1', '/posts/(?P<id>[1-9][0-9]*)/' . $route, [
                    'methods' => $method, 'callback' => __NAMESPACE__ . '\\' . $callback,
                    'permission_callback' => __NAMESPACE__ . '\\permission',
                ]);
            }
        }
    });
    add_filter('rest_pre_serve_request', static function ($served, $response, $request, $server) {
        if (selected_route($request->get_route())) {
            $server->send_header('Cache-Control', 'private, no-store, max-age=0');
            $server->send_header('Pragma', 'no-cache');
        }
        return $served;
    }, PHP_INT_MAX, 4);
    add_action('admin_menu', static function () {
        $screen = add_posts_page('NotePress 写作', 'NotePress 写作', 'edit_posts', 'notepress-preview', __NAMESPACE__ . '\\page');
        if ($screen) {
            add_action("load-$screen", static function () {
                wp_enqueue_style('notepress-author', plugins_url('author.css', __FILE__), [],
                    substr(hash_file('sha256', __DIR__ . '/author.css'), 0, 16));
            });
        }
    });
    add_filter('post_row_actions', static function ($actions, $post) {
        if ($post->post_type === 'post' && (int) $post->post_author === get_current_user_id() &&
            in_array($post->post_status, ['draft', 'publish'], true) && $post->post_password === '' &&
            \NotePress\Guards\can_edit_post($post->ID)) {
            $actions['notepress-preview'] = '<a href="' .
                esc_url(add_query_arg(['page' => 'notepress-preview', 'post' => $post->ID], admin_url('edit.php'))) .
                '">NotePress 写作</a>';
        }
        return $actions;
    }, 10, 2);
}
