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

function document($preview) {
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
    $images = $configuration['image_urls'] ? implode(' ', $configuration['image_urls']) : "'none'";
    $policy = "default-src 'none'; script-src 'none'; style-src 'none'; img-src $images; " .
        "frame-src 'none'; connect-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'";
    return '<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="' .
        esc_attr($policy) . '"><meta name="referrer" content="no-referrer"><title>NotePress 预览</title></head><body>' .
        $processor->get_updated_html() . '</body></html>';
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
        $preview = checked(\NotePress\Preview\issue($input));
        return ['schema' => 'np-http-preview-v1', 'preview' => $preview,
            'document_version' => 'np-preview-document-v1', 'document' => document($preview),
            'write_authorized' => false];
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
        '<p>编辑不会改变公开文章。保存工作稿后，检查并预览，再明确发布到原文章。</p>' .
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
        '<button type="button" class="button button-primary" id="notepress-author-save" disabled>保存工作稿</button></p>' .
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
        '<h2>预览与发布</h2><p role="status" aria-live="polite" id="notepress-preview-status">正在读取选中的文章…</p>' .
        '<p><button type="button" class="button" id="notepress-preview-check" disabled>检查并预览</button></p>' .
        '<iframe id="notepress-preview-frame" title="Markdown 工作稿预览" sandbox="" width="100%" height="640" hidden></iframe>' .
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
