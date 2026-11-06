<?php

namespace NotePress\MediaUpload;

use NotePress\Storage\Failure;
use function NotePress\Storage\{authorize, error, row, sql};
use function NotePress\PairedWork\{checked, keys_equal};

defined('ABSPATH') || exit;

function metadata($request) {
    if (!keys_equal($request, ['action', 'actor', 'base', 'expected_epoch', 'expected_revision',
            'length', 'mime', 'operation_id', 'post', 'schema', 'sha256', 'site']) ||
        $request['schema'] !== 'np-media-upload-request-v1' || $request['action'] !== 'upload-image' ||
        $request['site'] !== \NotePress\site_binding()['id'] ||
        $request['actor'] !== get_current_user_id() || !$request['actor'] ||
        !is_int($request['post']) || $request['post'] < 1 || $request['post'] > 9007199254740991 ||
        !is_string($request['operation_id']) || !preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $request['operation_id']) ||
        !is_string($request['base']) || !preg_match('/^np-native-state-v1:sha256:[a-f0-9]{64}$/D', $request['base']) ||
        !is_string($request['sha256']) || !preg_match('/^[a-f0-9]{64}$/D', $request['sha256']) ||
        !is_int($request['length']) || $request['length'] < 1 || $request['length'] > 5242880 ||
        !in_array($request['mime'], ['image/png', 'image/jpeg'], true)) {
        throw new Failure('media_request_invalid', 422);
    }
    foreach (['expected_epoch', 'expected_revision'] as $key) {
        if (!is_int($request[$key]) || $request[$key] < 0 || $request[$key] > 9007199254740991) {
            throw new Failure('media_request_invalid', 422);
        }
    }
    return $request;
}

function request_hash($request) {
    unset($request['bytes']);
    return hash('sha256', \NotePress\Snapshot\canonical((object) metadata($request)));
}

function input($request) {
    if (!is_array($request) || !is_string($request['bytes'] ?? null) || strlen($request['bytes']) > 6990508) {
        throw new Failure('media_request_invalid', 422);
    }
    $encoded = $request['bytes'];
    unset($request['bytes']);
    $request = metadata($request);
    $bytes = base64_decode($encoded, true);
    if ($bytes === false || base64_encode($bytes) !== $encoded || strlen($bytes) !== $request['length'] ||
        !hash_equals($request['sha256'], hash('sha256', $bytes)) ||
        $request['length'] > wp_max_upload_size()) {
        throw new Failure('media_bytes_invalid', 422);
    }
    $image = @getimagesizefromstring($bytes);
    $extension = $request['mime'] === 'image/png' ? 'png' : 'jpg';
    if (!$image || ($image['mime'] ?? null) !== $request['mime'] ||
        $image[0] < 1 || $image[1] < 1 || $image[0] > 8192 || $image[1] > 8192 ||
        $image[0] * $image[1] > 4194304 ||
        (wp_check_filetype('notepress.' . $extension, get_allowed_mime_types())['type'] ?? null) !== $request['mime']) {
        throw new Failure('media_image_invalid', 422);
    }
    return [$request, $bytes];
}

function selected($request, $intent, $expected_permissions = null) {
    global $wpdb;
    $post = row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE", $request['post']));
    $permissions = \NotePress\Storage\require_current_permissions($expected_permissions);
    authorize($request['site'], $post);
    if (!current_user_can('upload_files')) {
        throw new Failure('media_upload_forbidden', 403);
    }
    if ($intent) {
        sql($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id=%d ORDER BY meta_id FOR UPDATE", $request['post']));
        $articles = \NotePress\PairedWork\tables()['articles'];
        $article = row($wpdb->prepare("SELECT * FROM $articles WHERE post_id=%d FOR UPDATE", $request['post']));
        $work = \NotePress\PairedWork\current_work($request['site'], $request['post'], $article);
        if (($article ? \NotePress\Snapshot\integer($article['writer_epoch']) : 0) !== $request['expected_epoch'] ||
            ($work ? $work['revision'] : 0) !== $request['expected_revision']) {
            throw new Failure('media_authority_conflict', 409);
        }
        if (!$article && \NotePress\Storage\work($request['post'], $request['actor'])) {
            throw new Failure('legacy_work_requires_reconciliation', 409);
        }
        $native = checked(\NotePress\Snapshot\read_native_state($request['site'], $request['post']));
        if ($native['fingerprint'] !== $request['base']) {
            throw new Failure('media_base_conflict', 409);
        }
    }
    return $permissions;
}

function validate_result($result, $site, $post_id, $operation_id, $hash) {
    global $wpdb;
    $result = $result instanceof \stdClass ? get_object_vars($result) : $result;
    $abandoned = ($result['schema'] ?? null) === 'np-media-abandoned-result-v1';
    $fields = $abandoned ?
        ['action', 'actor', 'attachment', 'files_may_remain', 'operation_id', 'post', 'request_hash', 'schema', 'site'] :
        ['action', 'actor', 'attachment', 'media', 'media_digest', 'operation_id', 'post', 'reference',
            'request', 'request_hash', 'schema', 'site'];
    if (!keys_equal($result, $fields) ||
        !in_array($result['schema'], ['np-media-upload-result-v1', 'np-media-abandoned-result-v1'], true) ||
        $result['action'] !== ($abandoned ? 'abandon-upload' : 'upload-image') ||
        $result['site'] !== $site || $result['actor'] !== get_current_user_id() ||
        $result['post'] !== $post_id || $result['operation_id'] !== $operation_id ||
        $result['request_hash'] !== $hash ||
        !current_user_can('upload_files')) {
        throw new Failure('operation_result_unavailable', 409);
    }
    if ($abandoned) {
        if ($result['attachment'] !== null || $result['files_may_remain'] !== true) {
            throw new Failure('operation_result_unavailable', 409);
        }
        return $result;
    }
    if (!$result['request'] instanceof \stdClass) {
        throw new Failure('operation_result_unavailable', 409);
    }
    $request = metadata(get_object_vars($result['request']));
    foreach (['site', 'actor', 'post', 'operation_id'] as $key) {
        if ($request[$key] !== $result[$key]) {
            throw new Failure('operation_result_unavailable', 409);
        }
    }
    if (!hash_equals(request_hash($request), $hash)) {
        throw new Failure('operation_result_unavailable', 409);
    }
    $attachment = $result['attachment'];
    $media = $result['media'];
    if (!is_int($attachment) || $attachment < 1 || $attachment > 9999999999 ||
        $result['reference'] !== 'notepress-media:' . $attachment || !$media instanceof \stdClass ||
        ($media->id ?? null) !== $attachment || ($media->owner ?? null) !== $request['actor'] ||
        ($media->mime ?? null) !== $request['mime'] ||
        $result['media_digest'] !== 'np-media-upload-v1:sha256:' . hash('sha256', \NotePress\Snapshot\canonical($media))) {
        throw new Failure('operation_result_unavailable', 409);
    }
    $post = row($wpdb->prepare("SELECT ID,post_author,post_parent,post_type FROM {$wpdb->posts} WHERE ID=%d", $attachment));
    $anchors = \NotePress\Snapshot\rows($wpdb->prepare(
        "SELECT meta_key,meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='_notepress_upload' LIMIT 2", $attachment));
    $anchor = ['schema' => 'np-media-provenance-v1', 'site' => $site, 'actor' => $request['actor'],
        'post' => $post_id, 'operation_id' => $operation_id, 'request_hash' => $hash,
        'attachment' => $attachment, 'media_digest' => $result['media_digest']];
    if (!$post || (int) $post['post_author'] !== $request['actor'] || (int) $post['post_parent'] !== $post_id ||
        $post['post_type'] !== 'attachment' || count($anchors) !== 1 || $anchors[0]['meta_key'] !== '_notepress_upload' ||
        \NotePress\Snapshot\canonical(json_decode($anchors[0]['meta_value'], false, 16, JSON_THROW_ON_ERROR)) !==
            \NotePress\Snapshot\canonical((object) $anchor)) {
        throw new Failure('operation_result_unavailable', 409);
    }
    return $result;
}

function execute($input, $abandon = false) {
    global $wpdb;
    $original = $wpdb;
    $previous = $original->suppress_errors(true);
    $scoped = null;
    $transaction = false;
    $commit_attempted = false;
    $operation_attempted = false;
    $core_attempted = false;
    $cache_ids = [];
    $result = null;
    try {
        if ($abandon) {
            if (!keys_equal($input, ['actor', 'operation_id', 'post', 'request_hash', 'schema', 'site']) ||
                $input['schema'] !== 'np-media-abandon-request-v1' ||
                $input['site'] !== \NotePress\site_binding()['id'] || $input['actor'] !== get_current_user_id() ||
                !$input['actor'] || !is_int($input['post']) || $input['post'] < 1 || $input['post'] > 9007199254740991 ||
                !is_string($input['operation_id']) || !preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $input['operation_id']) ||
                !is_string($input['request_hash']) || !preg_match('/^[a-f0-9]{64}$/D', $input['request_hash'])) {
                throw new Failure('media_request_invalid', 422);
            }
            $request = $input;
            $hash = $input['request_hash'];
        } else {
            [$request, $bytes] = input($input);
            $hash = request_hash($request);
        }
        \NotePress\Storage\require_idle_connection();
        if (get_class($original) !== 'wpdb' || is_multisite()) {
            throw new Failure('database_transport_unsupported', 503);
        }
        $scoped = new \NotePress\Storage\TransactionDatabase(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $scoped->hide_errors();
        $scoped->suppress_errors(true);
        if (!$scoped->ready || is_wp_error($scoped->set_prefix($original->prefix))) {
            throw new Failure('storage_unavailable', 503);
        }
        $wpdb = $scoped;
        \NotePress\PairedWork\require_schema();
        sql('SET SESSION innodb_lock_wait_timeout=3');
        sql('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        sql('START TRANSACTION');
        $transaction = true;
        $operations = \NotePress\Storage\table();
        $operation_attempted = true;
        $inserted = sql($wpdb->prepare(
            "INSERT IGNORE INTO $operations (actor_id,operation_id,site_binding,post_id,request_hash,state,result_json)
            VALUES (%d,%s,%s,%d,%s,'pending',%s)", $request['actor'], $request['operation_id'],
            $request['site'], $request['post'], $hash,
            $abandon ? 'null' : json_encode($request, JSON_THROW_ON_ERROR))) === 1;
        $entry = row($wpdb->prepare("SELECT * FROM $operations WHERE actor_id=%d AND operation_id=%s FOR UPDATE",
            $request['actor'], $request['operation_id']));
        \NotePress\Storage\require_operation_request($entry, $hash);
        if (!$entry || $entry['site_binding'] !== $request['site'] || (int) $entry['post_id'] !== $request['post']) {
            throw new Failure('operation_binding_conflict', 409);
        }
        $permissions = selected($request, false);
        $cache_ids[] = $request['post'];
        if ($entry['state'] === 'complete') {
            $result = validate_result(json_decode($entry['result_json'], false, 32, JSON_THROW_ON_ERROR),
                $request['site'], $request['post'], $request['operation_id'], $hash);
            sql('ROLLBACK');
            $transaction = false;
        } else {
            if ($entry['state'] !== 'pending') {
                throw new Failure('pending', 503);
            }
            if (!$abandon || !$inserted) {
                $retained = metadata(json_decode($entry['result_json'], true, 16, JSON_THROW_ON_ERROR));
                if (!hash_equals(request_hash($retained), $hash) ||
                    $retained['post'] !== $request['post'] || $retained['operation_id'] !== $request['operation_id']) {
                    throw new Failure('operation_result_unavailable', 409);
                }
                $request = $retained;
            }
            if ($abandon) {
                $result = ['schema' => 'np-media-abandoned-result-v1', 'action' => 'abandon-upload',
                    'site' => $request['site'], 'actor' => $request['actor'], 'post' => $request['post'],
                    'operation_id' => $request['operation_id'], 'request_hash' => $hash,
                    'attachment' => null, 'files_may_remain' => true];
            } else {
                if (!$inserted) {
                    throw new Failure('pending', 503);
                }
                selected($request, true, $permissions);
                \NotePress\Publication\require_native_context(false);
                $commit_attempted = true;
                sql('COMMIT');
                $transaction = false;
                $commit_attempted = false;
                sql('START TRANSACTION');
                $transaction = true;
                $entry = row($wpdb->prepare("SELECT * FROM $operations WHERE actor_id=%d AND operation_id=%s FOR UPDATE",
                    $request['actor'], $request['operation_id']));
                \NotePress\Storage\require_operation_request($entry, $hash);
                $permissions = selected($request, false);
                if ($entry['state'] === 'complete') {
                    $result = validate_result(json_decode($entry['result_json'], false, 32, JSON_THROW_ON_ERROR),
                        $request['site'], $request['post'], $request['operation_id'], $hash);
                } else {
                    if ($entry['state'] !== 'pending' ||
                        metadata(json_decode($entry['result_json'], true, 16, JSON_THROW_ON_ERROR)) !== $request) {
                        throw new Failure('operation_result_unavailable', 409);
                    }
                    selected($request, true, $permissions);
                    \NotePress\Publication\require_native_context(false);
                    $core_attempted = true;
                    $result = $wpdb->core_write(static function () use ($request, $bytes, $hash, &$cache_ids) {
                        $extension = $request['mime'] === 'image/png' ? 'png' : 'jpg';
                        $upload = wp_upload_bits('notepress-' . bin2hex(random_bytes(16)) . '.' . $extension, null, $bytes);
                        if (!is_array($upload) || !empty($upload['error']) || !is_string($upload['file'] ?? null)) {
                            throw new Failure('media_file_write_failed', 500);
                        }
                        $uploads = wp_get_upload_dir();
                        $root = realpath($uploads['basedir']);
                        $path = realpath($upload['file']);
                        if (!$root || !$path || !str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
                            throw new Failure('media_file_write_failed', 500);
                        }
                        $files = [];
                        $total = 0;
                        $observed = \NotePress\Snapshot\image_file(substr($path, strlen($root) + 1), $uploads, $files, $total);
                        if ($observed->sha256 !== $request['sha256'] || filesize($path) !== $request['length'] ||
                            $observed->mime !== $request['mime']) {
                            throw new Failure('media_file_changed', 409);
                        }
                        $editor = wp_get_image_editor($path);
                        if (is_wp_error($editor) || !$editor instanceof \WP_Image_Editor ||
                            $editor->get_size() !== ['width' => $observed->width, 'height' => $observed->height]) {
                            throw new Failure('media_decode_failed', 422);
                        }
                        unset($editor);
                        require_once ABSPATH . 'wp-admin/includes/image.php';
                        $attachment = wp_insert_attachment(wp_slash([
                            'post_author' => $request['actor'], 'post_parent' => $request['post'],
                            'post_status' => 'inherit', 'post_mime_type' => $request['mime'],
                            'post_title' => 'NotePress image', 'post_content' => '', 'post_excerpt' => '',
                        ]), $path, $request['post'], true);
                        if (is_wp_error($attachment) || !is_int($attachment) || $attachment < 1 || $attachment > 9999999999) {
                            throw new Failure('media_attachment_failed', 500);
                        }
                        $cache_ids[] = $attachment;
                        $metadata = wp_generate_attachment_metadata($attachment, $path);
                        if (!is_array($metadata) || empty($metadata['width']) || empty($metadata['height'])) {
                            throw new Failure('media_metadata_failed', 500);
                        }
                        wp_update_attachment_metadata($attachment, $metadata);
                        $current = \NotePress\Snapshot\attachment($attachment, $uploads);
                        $media = \NotePress\Snapshot\media([$attachment => array_keys($current['candidates'])], 0, $uploads)[0];
                        $digest = 'np-media-upload-v1:sha256:' . hash('sha256', \NotePress\Snapshot\canonical($media));
                        $anchor = ['schema' => 'np-media-provenance-v1', 'site' => $request['site'],
                            'actor' => $request['actor'], 'post' => $request['post'],
                            'operation_id' => $request['operation_id'], 'request_hash' => $hash,
                            'attachment' => $attachment, 'media_digest' => $digest];
                        if (!add_post_meta($attachment, '_notepress_upload', wp_slash(json_encode($anchor, JSON_THROW_ON_ERROR)), true)) {
                            throw new Failure('media_provenance_failed', 500);
                        }
                        return ['schema' => 'np-media-upload-result-v1', 'action' => 'upload-image',
                            'site' => $request['site'], 'actor' => $request['actor'], 'post' => $request['post'],
                            'operation_id' => $request['operation_id'], 'request_hash' => $hash,
                            'request' => (object) $request, 'attachment' => $attachment,
                            'reference' => 'notepress-media:' . $attachment, 'media' => $media, 'media_digest' => $digest];
                    });
                    selected($request, true, $permissions);
                }
            }
            $result = validate_result($result, $request['site'], $request['post'], $request['operation_id'], $hash);
            if ($entry['state'] === 'pending' && sql($wpdb->prepare(
                "UPDATE $operations SET state='complete',result_json=%s WHERE actor_id=%d AND operation_id=%s AND state='pending'",
                json_encode($result, JSON_THROW_ON_ERROR), $request['actor'], $request['operation_id'])) !== 1) {
                throw new Failure('operation_result_unavailable', 409);
            }
            selected($request, false, $permissions);
            $commit_attempted = true;
            sql('COMMIT');
            $transaction = false;
            $commit_attempted = false;
        }
    } catch (\Throwable $failure) {
        if ($transaction) {
            try {
                if ($wpdb->query('ROLLBACK') === false) {
                    $commit_attempted = true;
                }
            } catch (\Throwable $rollback_failure) {
                $commit_attempted = true;
            }
        }
        $result = $commit_attempted || ($operation_attempted && $failure instanceof Failure &&
            $failure->getMessage() === 'database_failed') ?
            new \WP_Error('notepress_internal_pending', 'Use the original media operation lookup.',
                ['status' => 503, 'outcome' => 'unknown']) : error($failure);
    } finally {
        $wpdb = $original;
        $cleanup = \NotePress\Storage\clear_caches($cache_ids);
        if ($core_attempted && !\NotePress\Publication\clear_cache()) {
            $cleanup = false;
        }
        try {
            if ($scoped && $scoped->ready && !$scoped->close()) {
                $cleanup = false;
            }
        } catch (\Throwable $close_failure) {
            $cleanup = false;
        }
        $original->suppress_errors($previous);
        if (!$cleanup) {
            $result = new \WP_Error('notepress_internal_pending', 'Use the original media operation lookup.',
                ['status' => 503, 'outcome' => 'unknown']);
        }
    }
    return $result;
}
