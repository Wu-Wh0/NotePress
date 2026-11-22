<?php
/**
 * Plugin Name: NotePress
 * Description: Controlled writing for the NotePress paired-plugin development candidate.
 * Version: 0.3.2
 * Requires at least: 7.1.4
 * Requires PHP: 8.3
 * License: GPL-3.0-or-later
 * Text Domain: notepress
 */

namespace NotePress;

defined('ABSPATH') || exit;

require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/snapshot.php';
require_once __DIR__ . '/guards.php';
require_once __DIR__ . '/render.php';
require_once __DIR__ . '/content.php';
require_once __DIR__ . '/paired-work.php';
require_once __DIR__ . '/publication.php';
require_once __DIR__ . '/drafts.php';
require_once __DIR__ . '/media-upload.php';
require_once __DIR__ . '/preview.php';
require_once __DIR__ . '/http-preview.php';
HttpPreview\register_hooks();
Guards\register_hooks();
add_action('init', __NAMESPACE__ . '\\Storage\\register_type');
register_activation_hook(__FILE__, static function () {
    $result = Storage\install_schema();
    if (is_wp_error($result)) {
        wp_die(esc_html($result->get_error_message()));
    }
    $result = PairedWork\install_schema();
    if (is_wp_error($result)) {
        wp_die(esc_html($result->get_error_message()));
    }
    $result = Preview\install_schema();
    if (is_wp_error($result)) {
        wp_die(esc_html($result->get_error_message()));
    }
    $result = Preview\install_key();
    if (is_wp_error($result)) {
        wp_die(esc_html($result->get_error_message()));
    }
});

function authenticate() {
    if (!is_user_logged_in()) {
        return new \WP_Error('notepress_authentication_required', 'Authentication required.', ['status' => 401]);
    }
    if (!current_user_can('edit_posts')) {
        return new \WP_Error('notepress_forbidden', 'Post editing capability required.', ['status' => 403]);
    }
    return true;
}

function readable_post($request) {
    $authenticated = authenticate();
    if (is_wp_error($authenticated)) {
        return $authenticated;
    }
    $post = get_post((int) $request['id']);
    if (!$post || $post->post_type !== 'post' || !in_array($post->post_status, ['draft', 'publish'], true) || $post->post_password !== '') {
        return new \WP_Error('notepress_not_found', 'Supported post not found.', ['status' => 404]);
    }
    if ((int) $post->post_author !== get_current_user_id() || !Guards\can_edit_post($post->ID)) {
        return new \WP_Error('notepress_forbidden', 'Only your own editable posts are available.', ['status' => 403]);
    }
    return true;
}

function site_binding() {
    $home = home_url('/');
    return ['id' => 'np-home-sha256:' . hash('sha256', $home), 'home_url' => $home, 'kind' => 'home-url-bound'];
}

function metadata($post) {
    return [
        'id' => (int) $post->ID,
        'type' => 'post',
        'status' => $post->post_status,
        'owner' => (int) $post->post_author,
        'title' => $post->post_title,
        'modified_gmt' => $post->post_modified_gmt,
        'link' => get_permalink($post),
    ];
}

function capabilities() {
    return [
        'protocol' => ['version' => '1-controlled-candidate', 'mode' => 'paired-controlled'],
        'plugin_version' => '0.3.2',
        'tested_baseline' => ['wordpress' => '7.1.4', 'php' => '8.3.36'],
        'site' => site_binding(),
        'actor' => get_current_user_id(),
        'features' => [
            'list_posts' => true, 'read_post' => true, 'check_post_changes' => true, 'operation_read' => true,
            'operation_end' => true, 'operation_status' => true,
            'trusted_markdown' => false,
            'work_read' => true, 'prepare_work' => true, 'adopt_work' => true, 'save_work' => true,
            'reconcile_work' => true, 'release_work' => true, 'create_draft' => true, 'import' => false,
            'preview' => true, 'preview_receipt' => true, 'publish' => true, 'media_write' => true,
        ],
        'versions' => ['fingerprint' => null, 'content' => null, 'render' => null,
            'change_check' => 'np-change-check-v1', 'change_check_fingerprint' => 'np-public-v1',
            'operation_result' => 'np-work-result-v1', 'owner_operation_result' => 'np-owner-result-v1',
            'operation_refusal_result' => 'np-operation-refusal-v1',
            'operation_end_request' => 'np-operation-end-request-v1',
            'operation_terminal' => 'np-operation-terminal-v1',
            'draft_request' => 'np-draft-request-v1', 'draft_operation_result' => 'np-draft-result-v1',
            'media_upload_request' => 'np-media-upload-request-v1',
            'media_upload_result' => 'np-media-upload-result-v1',
            'media_abandoned_result' => 'np-media-abandoned-result-v1',
            'publication_operation_result' => 'np-publication-result-v1',
            'reconciliation_operation_result' => 'np-reconciliation-result-v1',
            'preview_qualification' => 'np-preview-v1',
            'work_state' => 'np-work-state-v1', 'work_preparation' => 'np-work-preparation-v1',
            'work_preparation_request' => 'np-work-prepare-request-v1', 'http_preview' => 'np-http-preview-v1',
            'preview_document' => 'np-preview-document-v1',
            'qualified_publication_operation_result' => 'np-qualified-publication-result-v1'],
        'internal_renderer' => Render\availability(),
    ];
}

function list_posts($request) {
    $statuses = current_user_can('edit_published_posts') ? ['draft', 'publish'] : ['draft'];
    $query = new \WP_Query([
        'post_type' => 'post', 'post_status' => $statuses, 'author' => get_current_user_id(),
        'has_password' => false, 'posts_per_page' => (int) $request['per_page'],
        'paged' => (int) $request['page'], 'orderby' => 'ID', 'order' => 'ASC',
        'ignore_sticky_posts' => true,
    ]);
    $items = [];
    foreach ($query->posts as $post) {
        if (Guards\can_edit_post($post->ID)) {
            $items[] = metadata($post);
        }
    }
    return new \WP_REST_Response([
        'site' => site_binding(), 'actor' => get_current_user_id(), 'items' => $items,
        'page' => (int) $request['page'], 'per_page' => (int) $request['per_page'],
        'total' => (int) $query->found_posts, 'total_pages' => (int) $query->max_num_pages,
    ]);
}

function read_post($request) {
    $allowed = readable_post($request);
    if (is_wp_error($allowed)) {
        return $allowed;
    }
    $post = get_post((int) $request['id']);
    return [
        'site' => site_binding(), 'actor' => get_current_user_id(),
        'mode' => 'paired-read-only', 'management' => 'unavailable',
        'public' => array_merge(metadata($post), [
            'html' => $post->post_content, 'excerpt' => $post->post_excerpt,
            'markdown' => null, 'markdown_status' => 'missing-trusted-source',
            'fingerprint' => null, 'fingerprint_status' => 'unavailable',
        ]),
        'work' => null, 'work_status' => 'unavailable',
        'revision' => null, 'public_base' => null,
        'preview_receipt' => null, 'render_version' => null,
    ];
}

function check_post_changes($request) {
    $allowed = readable_post($request);
    if (is_wp_error($allowed)) {
        return $allowed;
    }
    $parameters = $request->get_params();
    $has_base = array_key_exists('base', $parameters);
    $base = $has_base ? $parameters['base'] : null;
    if ($has_base && (!is_string($base) || !preg_match('/\Anp-public-v1:sha256:[a-f0-9]{64}\z/', $base))) {
        return new \WP_Error('notepress_invalid_base', 'A complete np-public-v1 fingerprint is required.', ['status' => 400]);
    }
    $site = site_binding();
    $post_id = (int) $request['id'];
    $current = Snapshot\read($site['id'], $post_id);
    if (is_wp_error($current)) {
        return $current;
    }
    return [
        'schema' => 'np-change-check-v1', 'site' => $site, 'actor' => get_current_user_id(), 'post' => $post_id,
        'mode' => 'paired-read-only', 'current' => $current,
        'comparison' => !$has_base ? 'baseline-required' : (hash_equals($current['fingerprint'], $base) ? 'matches' : 'changed'),
        'write_authorized' => false,
    ];
}

function read_operation($request) {
    $query = $request->get_query_params();
    $request_hash = $query['request_hash'] ?? null;
    if (!is_string($request_hash) || !preg_match('/\A[a-f0-9]{64}\z/', $request_hash)) {
        return new \WP_Error('notepress_invalid_request_hash', 'The original complete request hash is required.', ['status' => 400]);
    }
    $route = $request->get_url_params();
    $post_id = (int) $route['id'];
    if ((string) $post_id !== $route['id']) {
        return new \WP_Error('notepress_invalid_post', 'A supported integer post ID is required.', ['status' => 400]);
    }
    return PairedWork\read_operation(site_binding()['id'], $post_id,
        $route['operation_id'], $request_hash);
}

add_action('rest_api_init', static function () {
    register_rest_route('notepress/v1', '/capabilities', [
        'methods' => \WP_REST_Server::READABLE, 'callback' => __NAMESPACE__ . '\\capabilities',
        'permission_callback' => __NAMESPACE__ . '\\authenticate',
    ]);
    register_rest_route('notepress/v1', '/posts', [
        'methods' => \WP_REST_Server::READABLE, 'callback' => __NAMESPACE__ . '\\list_posts',
        'permission_callback' => __NAMESPACE__ . '\\authenticate',
        'args' => [
            'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
            'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
        ],
    ]);
    register_rest_route('notepress/v1', '/posts/(?P<id>[1-9][0-9]*)', [
        'methods' => \WP_REST_Server::READABLE, 'callback' => __NAMESPACE__ . '\\read_post',
        'permission_callback' => __NAMESPACE__ . '\\readable_post',
        'args' => ['id' => ['type' => 'integer', 'minimum' => 1]],
    ]);
    register_rest_route('notepress/v1', '/posts/(?P<id>[1-9][0-9]*)/changes', [
        'methods' => \WP_REST_Server::READABLE, 'callback' => __NAMESPACE__ . '\\check_post_changes',
        'permission_callback' => __NAMESPACE__ . '\\readable_post',
        'args' => ['id' => ['type' => 'integer', 'minimum' => 1]],
    ]);
    register_rest_route('notepress/v1', '/posts/(?P<id>[1-9][0-9]*)/operations/(?P<operation_id>[A-Za-z0-9._:-]{1,64})', [
        'methods' => \WP_REST_Server::READABLE, 'callback' => __NAMESPACE__ . '\\read_operation',
        'permission_callback' => __NAMESPACE__ . '\\authenticate',
    ]);
});
