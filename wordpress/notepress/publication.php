<?php

namespace NotePress\Publication;

use NotePress\Storage\Failure;
use function NotePress\Storage\{encode, row, sql};
use function NotePress\PairedWork\{checked, keys_equal, version, request_hash};

defined('ABSPATH') || exit;

$notepress_publication_context = null;

function input($content) {
    if (!$content instanceof \stdClass || !is_array($content->terms ?? null) ||
        !is_string($content->markdown ?? null) || !is_string($content->title ?? null) ||
        !is_string($content->excerpt ?? null)) {
        throw new Failure('version_unavailable', 409);
    }
    $terms = ['category' => [], 'post_tag' => []];
    foreach ($content->terms as $term) {
        if (!$term instanceof \stdClass || !in_array($term->taxonomy ?? null, ['category', 'post_tag'], true) ||
            !is_int($term->term_id ?? null) || $term->term_id < 1) {
            throw new Failure('version_unavailable', 409);
        }
        $terms[$term->taxonomy][] = $term->term_id;
    }
    return ['markdown' => $content->markdown, 'title' => $content->title,
        'excerpt' => $content->excerpt, 'terms' => $terms];
}

function require_native_context($publish = true) {
    global $wpdb, $wp_object_cache, $_wp_suspend_cache_invalidation;
    if (!$wpdb instanceof \NotePress\Storage\TransactionDatabase ||
        !is_object($wp_object_cache) || get_class($wp_object_cache) !== 'WP_Object_Cache' ||
        wp_using_ext_object_cache() || $_wp_suspend_cache_invalidation || wp_defer_term_counting()) {
        throw new Failure('publication_context_unsupported', 503);
    }
    $engine = row($wpdb->prepare("SELECT ENGINE FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s", $wpdb->options));
    if (!$engine || $engine['ENGINE'] !== 'InnoDB') {
        throw new Failure('publication_context_unsupported', 503);
    }
    if ($publish && !current_user_can('publish_posts')) {
        throw new Failure('publication_forbidden', 403);
    }
}

function clear_cache() {
    global $wp_object_cache;
    return is_object($wp_object_cache) && get_class($wp_object_cache) === 'WP_Object_Cache' &&
        !wp_using_ext_object_cache() && wp_cache_flush();
}

function consume_native_update($postarr) {
    global $notepress_publication_context;
    $bound = $notepress_publication_context;
    if (!$bound || ($postarr['ID'] ?? null) !== $bound['fields']['ID']) {
        return false;
    }
    $notepress_publication_context = null;
    if (get_current_user_id() !== $bound['actor'] || !empty($postarr['meta_input'])) {
        return false;
    }
    foreach ($bound['fields'] as $key => $value) {
        if (!array_key_exists($key, $postarr) || wp_unslash($postarr[$key]) !== $value) {
            return false;
        }
    }
    return true;
}

function matches_content($content, $native) {
    if (!$native instanceof \stdClass || !($native->native ?? null) instanceof \stdClass ||
        !is_array($native->terms ?? null)) {
        return false;
    }
    $post = $native->native;
    return ($post->post_type ?? null) === 'post' && ($post->post_status ?? null) === 'publish' &&
        ($post->post_title ?? null) === $content->title && ($post->post_excerpt ?? null) === $content->excerpt &&
        ($post->post_content ?? null) === $content->html &&
        \NotePress\Snapshot\canonical($native->terms) === \NotePress\Snapshot\canonical($content->terms);
}

function update_native($site, $post_id, $content, $before) {
    global $wpdb, $notepress_publication_context;
    if ($notepress_publication_context !== null || !current_user_can('publish_post', $post_id)) {
        throw new Failure('publication_forbidden', 403);
    }
    $fields = ['ID' => $post_id, 'post_status' => 'publish', 'post_title' => $content->title,
        'post_content' => $content->html, 'post_excerpt' => $content->excerpt,
        'post_password' => '', 'tax_input' => input($content)['terms']];
    $fields['post_category'] = $fields['tax_input']['category'];
    foreach (['post_type', 'post_author', 'post_parent', 'post_name', 'post_content_filtered',
        'menu_order', 'comment_status', 'ping_status'] as $key) {
        $fields[$key] = $before['snapshot']->native->$key;
    }
    $notepress_publication_context = ['actor' => get_current_user_id(), 'fields' => $fields];
    try {
        $updated = checked($wpdb->core_write(static fn() => wp_update_post(wp_slash($fields), true)));
        if ($updated !== $post_id || $notepress_publication_context !== null) {
            throw new Failure('publication_native_failed', 500);
        }
    } finally {
        $notepress_publication_context = null;
    }
    $after = checked(\NotePress\Snapshot\read_native_state($site, $post_id));
    if (!matches_content($content, $after['snapshot'])) {
        throw new Failure('publication_content_changed', 409);
    }
    foreach (['post_author', 'post_parent', 'post_content_filtered', 'menu_order',
        'comment_status', 'ping_status', 'post_password_present', 'featured_media'] as $key) {
        if (encode($after['snapshot']->native->$key) !== encode($before['snapshot']->native->$key)) {
            throw new Failure('publication_content_changed', 409);
        }
    }
    $fresh = checked(\NotePress\Content\prepare($site, $post_id, input($content)));
    if (encode($fresh['content']) !== encode($content)) {
        throw new Failure('publication_content_changed', 409);
    }
    return $after;
}

function validate_result($result, $site, $post_id, $operation_id, $hash) {
    $qualified = ($result['schema'] ?? null) === 'np-qualified-publication-result-v1';
    $fields = ['action', 'actor', 'base', 'content_digest', 'input_base', 'input_operation',
            'link', 'operation_id', 'post', 'render_version', 'request_hash', 'revision', 'schema', 'site',
            'status', 'writer_epoch'];
    if ($qualified) {
        $fields = array_merge($fields, ['preview_ticket', 'preview_receipt_hash']);
        sort($fields, SORT_STRING);
    }
    if (!keys_equal($result, $fields) ||
        !in_array($result['schema'], ['np-publication-result-v1', 'np-qualified-publication-result-v1'], true) ||
        $result['action'] !== 'publish-work' || $result['request_hash'] !== $hash ||
        $result['operation_id'] !== $operation_id || $result['status'] !== 'publish' ||
        !is_string($result['input_operation'])) {
        throw new Failure('operation_result_unavailable', 409);
    }
    $published = version($site, $post_id, get_current_user_id(), $operation_id);
    $input = version($site, $post_id, get_current_user_id(), $result['input_operation']);
    foreach (['site', 'actor', 'post', 'operation_id', 'base', 'content_digest', 'writer_epoch', 'revision'] as $key) {
        if ($result[$key] !== $published[$key]) {
            throw new Failure('operation_result_unavailable', 409);
        }
    }
    $original = ['schema' => 'np-work-request-v1', 'action' => 'publish-work', 'site' => $site,
        'actor' => $input['actor'], 'post' => $post_id, 'operation_id' => $operation_id,
        'expected_epoch' => $input['writer_epoch'], 'expected_revision' => $input['revision'],
        'expected_content_digest' => $input['content_digest'], 'base' => $input['base'], 'content' => null];
    if ($qualified) {
        $original['schema'] = 'np-qualified-publication-request-v1';
        $original['preview_receipt'] = \NotePress\Preview\publication_receipt($result, $input);
    }
    if ($input['revision'] === PHP_INT_MAX || $published['revision'] !== $input['revision'] + 1 ||
        $published['writer_epoch'] !== $input['writer_epoch'] || $result['input_base'] !== $input['base'] ||
        encode($published['content']) !== encode($input['content']) ||
        $result['render_version'] !== $published['content']->render_version ||
        $result['render_version'] !== 'np-render-v1' || !matches_content($published['content'], $published['native']) ||
        $result['link'] !== ($published['native']->native->permalink ?? null) ||
        ($published['native']->native->post_author ?? null) !== $published['actor'] ||
        ($published['native']->native->ID ?? null) !== $post_id ||
        request_hash($original) !== $hash) {
        throw new Failure('operation_result_unavailable', 409);
    }
    return $result;
}

function read_source($site, $post_id, $article, $native) {
    global $wpdb;
    $record = \NotePress\Snapshot\meta($post_id, '_notepress_published_operation');
    if (!$record->exists) {
        return null;
    }
    $pointer = json_decode($record->value, true, 16, JSON_THROW_ON_ERROR);
    if (!keys_equal($pointer, ['actor', 'operation_id', 'schema']) ||
        $pointer['schema'] !== 'np-public-source-v1' || $pointer['actor'] !== get_current_user_id() ||
        !is_string($pointer['operation_id']) || !preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $pointer['operation_id'])) {
        throw new Failure('public_source_unavailable', 409);
    }
    $entry = row($wpdb->prepare('SELECT * FROM ' . \NotePress\Storage\table() .
        ' WHERE actor_id=%d AND operation_id=%s', $pointer['actor'], $pointer['operation_id']));
    if (!$entry || !is_string($entry['request_hash']) || !preg_match('/^[a-f0-9]{64}$/D', $entry['request_hash'])) {
        throw new Failure('public_source_unavailable', 409);
    }
    $result = \NotePress\PairedWork\operation_result($entry, $site, $post_id, $pointer['operation_id'], $entry['request_hash']);
    if (!in_array($result['schema'], ['np-publication-result-v1', 'np-qualified-publication-result-v1'], true) ||
        encode(\NotePress\Snapshot\meta($post_id, '_notepress_published_operation')) !== encode($record)) {
        throw new Failure('public_source_unavailable', 409);
    }
    return ['schema' => 'np-public-source-v1', 'operation' => $result,
        'version' => version($site, $post_id, $pointer['actor'], $pointer['operation_id']),
        'current' => $article && $article['state'] === 'active' &&
            (int) $article['writer_epoch'] === $result['writer_epoch'] && $native['fingerprint'] === $result['base']];
}

function store_pointer($post_id, $result) {
    global $wpdb;
    sql($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='_notepress_published_operation'", $post_id));
    sql($wpdb->prepare("INSERT INTO {$wpdb->postmeta} (post_id,meta_key,meta_value)
        VALUES (%d,'_notepress_published_operation',%s)", $post_id,
        encode(['schema' => 'np-public-source-v1', 'actor' => $result['actor'], 'operation_id' => $result['operation_id']])));
}
