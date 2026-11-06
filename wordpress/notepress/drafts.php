<?php

namespace NotePress\Drafts;

use NotePress\Storage\Failure;
use function NotePress\Storage\{authorize, error, row, sql};
use function NotePress\PairedWork\{checked, keys_equal};

defined('ABSPATH') || exit;

function input($request) {
    if (!keys_equal($request, ['action', 'actor', 'operation_id', 'post', 'schema', 'site', 'title']) ||
        $request['schema'] !== 'np-draft-request-v1' || $request['action'] !== 'create-draft' ||
        $request['site'] !== \NotePress\site_binding()['id'] ||
        $request['actor'] !== get_current_user_id() || !$request['actor'] || $request['post'] !== 0 ||
        !is_string($request['operation_id']) || !preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $request['operation_id']) ||
        !is_string($request['title']) || preg_match('//u', $request['title']) !== 1 ||
        str_contains($request['title'], "\0") || strlen($request['title']) > 1024 ||
        trim($request['title']) === '') {
        throw new Failure('draft_request_invalid', 422);
    }
    $request['title'] = \NotePress\Snapshot\text($request['title']);
    return $request;
}

function request_hash($request) {
    return hash('sha256', \NotePress\Snapshot\canonical((object) input($request)));
}

function require_creator() {
    $type = get_post_type_object('post');
    if (!$type || !current_user_can($type->cap->create_posts)) {
        throw new Failure('draft_creation_forbidden', 403);
    }
}

function validate_result($result, $site, $post_id, $operation_id, $hash) {
    $result = $result instanceof \stdClass ? get_object_vars($result) : $result;
    if (!keys_equal($result, ['action', 'actor', 'initial', 'operation_id', 'post',
            'request_hash', 'schema', 'site', 'title', 'write_authorized']) ||
        $result['schema'] !== 'np-draft-result-v1' || $result['action'] !== 'create-draft' ||
        $result['site'] !== $site || $result['actor'] !== get_current_user_id() ||
        !is_int($post_id) || $post_id < 1 || $post_id > 9007199254740991 ||
        $result['post'] !== $post_id || $result['operation_id'] !== $operation_id ||
        $result['request_hash'] !== $hash || $result['write_authorized'] !== false ||
        !$result['initial'] instanceof \stdClass) {
        throw new Failure('operation_result_unavailable', 409);
    }
    $original = ['schema' => 'np-draft-request-v1', 'action' => 'create-draft',
        'site' => $site, 'actor' => $result['actor'], 'post' => 0,
        'operation_id' => $operation_id, 'title' => $result['title']];
    $initial = $result['initial'];
    $snapshot = $initial->snapshot ?? null;
    $native = $snapshot->native ?? null;
    if (!hash_equals(request_hash($original), $hash) || !$snapshot instanceof \stdClass ||
        !$native instanceof \stdClass || ($initial->schema ?? null) !== 'np-native-state-v1' ||
        ($initial->write_authorized ?? null) !== false || ($snapshot->domain ?? null) !== 'notepress-native-state' ||
        ($snapshot->schema ?? null) !== 'np-native-state-v1' || ($snapshot->site ?? null) !== $site ||
        ($snapshot->post_id ?? null) !== $post_id || ($native->ID ?? null) !== $post_id ||
        ($native->post_author ?? null) !== $result['actor'] || ($native->post_type ?? null) !== 'post' ||
        ($native->post_status ?? null) !== 'draft' || ($native->post_title ?? null) !== $result['title'] ||
        ($native->post_content ?? null) !== '' || ($native->post_excerpt ?? null) !== '' ||
        ($native->post_parent ?? null) !== 0 || ($native->post_password_present ?? null) !== false ||
        ($native->post_content_filtered ?? null) !== '' || ($native->featured_media->exists ?? null) !== false ||
        ($snapshot->media ?? null) !== [] ||
        ($initial->fingerprint ?? null) !==
            'np-native-state-v1:sha256:' . hash('sha256', \NotePress\Snapshot\canonical($snapshot))) {
        throw new Failure('operation_result_unavailable', 409);
    }
    return $result;
}

function operation_result($entry, $site, $operation_id, $hash) {
    global $wpdb;
    require_creator();
    if (!$entry) {
        throw new Failure('pending', 503);
    }
    \NotePress\Storage\require_operation_request($entry, $hash);
    if ($entry['site_binding'] !== $site || (int) $entry['actor_id'] !== get_current_user_id() ||
        $entry['operation_id'] !== $operation_id || $entry['state'] !== 'complete') {
        throw new Failure('pending', 503);
    }
    $result = json_decode($entry['result_json'], false, 32, JSON_THROW_ON_ERROR);
    if (($result->schema ?? null) === 'np-operation-refusal-v1' &&
        ($result->action ?? null) === 'create-draft' && (int) $entry['post_id'] === 0) {
        return \NotePress\PairedWork\operation_result($entry, $site, 0, $operation_id, $hash);
    }
    $post_id = \NotePress\Snapshot\integer($entry['post_id']);
    authorize($site, row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id)));
    return validate_result($result, $site, $post_id, $operation_id, $hash);
}

function read_operation($site, $operation_id, $hash) {
    global $wpdb;
    try {
        if ($site !== \NotePress\site_binding()['id'] || !is_string($operation_id) ||
            !preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $operation_id) ||
            !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            throw new Failure('draft_request_invalid', 422);
        }
        return operation_result(row($wpdb->prepare(
            'SELECT * FROM ' . \NotePress\Storage\table() . ' WHERE actor_id=%d AND operation_id=%s',
            get_current_user_id(), $operation_id)), $site, $operation_id, $hash);
    } catch (\Throwable $failure) {
        return error($failure);
    }
}

function create($request) {
    global $wpdb;
    $original = $wpdb;
    $previous = $original->suppress_errors(true);
    $scoped = null;
    $transaction = false;
    $commit_attempted = false;
    $can_refuse = false;
    $refusal_committed = false;
    $core_attempted = false;
    $cache_ids = [];
    $result = null;
    try {
        $request = input($request);
        $hash = request_hash($request);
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
        sql('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        sql('START TRANSACTION');
        $transaction = true;
        $operations = \NotePress\Storage\table();
        $inserted = sql($wpdb->prepare(
            "INSERT IGNORE INTO $operations (actor_id,operation_id,site_binding,post_id,request_hash,state)
            VALUES (%d,%s,%s,0,%s,'pending')",
            $request['actor'], $request['operation_id'], $request['site'], $hash)) === 1;
        $entry = row($wpdb->prepare("SELECT * FROM $operations WHERE actor_id=%d AND operation_id=%s FOR UPDATE",
            $request['actor'], $request['operation_id']));
        \NotePress\Storage\require_operation_request($entry, $hash);
        if ($inserted && $entry['state'] === 'pending') {
            sql('SAVEPOINT notepress_original_draft');
            $can_refuse = true;
        }
        $permissions = \NotePress\Storage\require_current_permissions();
        require_creator();
        if ($entry['state'] === 'complete') {
            $result = operation_result($entry, $request['site'], $request['operation_id'], $hash);
            sql('ROLLBACK');
            $transaction = false;
            if ($result['schema'] === 'np-operation-refusal-v1') {
                $result = error(new Failure($result['reason'], 409));
            }
        } else {
            if (!$inserted || $entry['site_binding'] !== $request['site'] || (int) $entry['post_id'] !== 0) {
                throw new Failure('pending', 503);
            }
            \NotePress\Publication\require_native_context(false);
            $core_attempted = true;
            $post_id = checked($wpdb->core_write(static fn() => wp_insert_post(wp_slash([
                'post_author' => $request['actor'], 'post_type' => 'post', 'post_status' => 'draft',
                'post_title' => $request['title'], 'post_content' => '', 'post_excerpt' => '',
                'post_password' => '', 'post_parent' => 0,
            ]), true)));
            if (!is_int($post_id) || $post_id < 1 || $post_id > 9007199254740991) {
                throw new Failure('draft_native_failed', 500);
            }
            $cache_ids[] = $post_id;
            $tables = \NotePress\PairedWork\tables();
            if (\NotePress\Snapshot\meta($post_id, '_notepress_owner')->exists ||
                row($wpdb->prepare("SELECT post_id FROM {$tables['articles']} WHERE post_id=%d", $post_id)) ||
                row($wpdb->prepare("SELECT ID FROM {$wpdb->posts}
                    WHERE post_parent=%d AND post_type='notepress_work' LIMIT 1", $post_id))) {
                throw new Failure('draft_native_changed', 409);
            }
            $initial = checked(\NotePress\Snapshot\read_native_state($request['site'], $post_id));
            $result = validate_result(['schema' => 'np-draft-result-v1', 'action' => 'create-draft',
                'site' => $request['site'], 'actor' => $request['actor'], 'post' => $post_id,
                'operation_id' => $request['operation_id'], 'request_hash' => $hash,
                'title' => $request['title'], 'initial' => (object) $initial, 'write_authorized' => false],
                $request['site'], $post_id, $request['operation_id'], $hash);
            if (sql($wpdb->prepare(
                "UPDATE $operations SET post_id=%d,state='complete',result_json=%s
                WHERE actor_id=%d AND operation_id=%s AND state='pending' AND post_id=0",
                $post_id, json_encode($result, JSON_THROW_ON_ERROR), $request['actor'], $request['operation_id'])) !== 1) {
                throw new Failure('operation_result_unavailable', 409);
            }
            \NotePress\Storage\require_current_permissions($permissions);
            require_creator();
            authorize($request['site'], row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id)));
            $commit_attempted = true;
            sql('COMMIT');
            $transaction = false;
        }
    } catch (\Throwable $failure) {
        if ($transaction && $can_refuse && !$commit_attempted) {
            try {
                sql('ROLLBACK TO SAVEPOINT notepress_original_draft');
                if (!\NotePress\Storage\clear_caches($cache_ids) ||
                    ($core_attempted && !\NotePress\Publication\clear_cache())) {
                    throw new Failure('cleanup_failed', 503);
                }
                $reason = $failure instanceof Failure ? $failure->getMessage() : 'draft_refused';
                if (!preg_match('/^[a-z][a-z0-9_]{0,95}$/D', $reason)) {
                    $reason = 'draft_refused';
                }
                $proof = ['schema' => 'np-operation-refusal-v1', 'outcome' => 'not-committed',
                    'action' => 'create-draft', 'site' => $request['site'], 'actor' => $request['actor'],
                    'post' => 0, 'operation_id' => $request['operation_id'], 'request_hash' => $hash,
                    'reason' => $reason];
                if (sql($wpdb->prepare(
                    "UPDATE $operations SET state='complete',result_json=%s
                    WHERE actor_id=%d AND operation_id=%s AND state='pending' AND post_id=0",
                    json_encode($proof, JSON_THROW_ON_ERROR), $request['actor'], $request['operation_id'])) !== 1) {
                    throw new Failure('operation_result_unavailable', 409);
                }
                $commit_attempted = true;
                sql('COMMIT');
                $transaction = false;
                $refusal_committed = true;
            } catch (\Throwable $settlement_failure) {}
        }
        if ($transaction) {
            try {
                if ($wpdb->query('ROLLBACK') === false) {
                    $commit_attempted = true;
                }
            } catch (\Throwable $rollback_failure) {
                $commit_attempted = true;
            }
        }
        $result = $commit_attempted && !$refusal_committed ?
            new \WP_Error('notepress_internal_pending', 'Use the original draft operation lookup; do not create a replacement.',
                ['status' => 503, 'outcome' => 'unknown']) : error($failure);
    } finally {
        $wpdb = $original;
        $cleanup_ok = \NotePress\Storage\clear_caches($cache_ids);
        if ($core_attempted && !\NotePress\Publication\clear_cache()) {
            $cleanup_ok = false;
        }
        try {
            if ($scoped && $scoped->ready && !$scoped->close()) {
                $cleanup_ok = false;
            }
        } catch (\Throwable $close_failure) {
            $cleanup_ok = false;
        }
        $original->suppress_errors($previous);
        if (!$cleanup_ok) {
            $result = new \WP_Error('notepress_internal_pending', 'Use original operation lookup; cleanup failed.',
                ['status' => 503, 'outcome' => 'unknown', 'cleanup_failed' => true]);
        }
    }
    return $result;
}
