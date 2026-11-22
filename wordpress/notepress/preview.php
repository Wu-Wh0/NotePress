<?php

namespace NotePress\Preview;

use NotePress\Storage\Failure;
use function NotePress\Storage\{encode, error, sql};
use function NotePress\PairedWork\{checked, keys_equal};

defined('ABSPATH') || exit;

const KEY_OPTION = 'notepress_preview_signing';
const LIFETIME = 300;

function key() {
    global $wpdb;
    $rows = \NotePress\Snapshot\rows($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s LIMIT 2", KEY_OPTION));
    if (count($rows) !== 1) {
        throw new Failure('preview_key_unavailable', 503);
    }
    $value = json_decode($rows[0]['option_value'], true, 8, JSON_THROW_ON_ERROR);
    if (!keys_equal($value, ['key_id', 'schema', 'secret']) || $value['schema'] !== 'np-preview-key-v1' ||
        !is_string($value['key_id']) || !preg_match('/^[a-f0-9]{32}$/D', $value['key_id']) ||
        !is_string($value['secret']) || !preg_match('/^[a-f0-9]{64}$/D', $value['secret'])) {
        throw new Failure('preview_key_unavailable', 503);
    }
    return ['value' => $value, 'stored' => $rows[0]['option_value']];
}

function replace_key($initial) {
    global $wpdb;
    $previous = $wpdb->suppress_errors(true);
    try {
        $rows = \NotePress\Snapshot\rows($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s LIMIT 2", KEY_OPTION));
        if (!$initial && !$rows) {
            throw new Failure('preview_key_unavailable', 503);
        }
        $old = $rows ? key() : null;
        $value = ['schema' => 'np-preview-key-v1', 'key_id' => bin2hex(random_bytes(16)),
            'secret' => bin2hex(random_bytes(32))];
        if ($old) {
            if (sql($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s,autoload='off'
                WHERE option_name=%s AND BINARY option_value=BINARY %s", encode($value), KEY_OPTION, $old['stored'])) !== 1) {
                throw new Failure('preview_key_changed', 409);
            }
        } elseif (!add_option(KEY_OPTION, encode($value), '', false)) {
            throw new Failure('preview_key_changed', 409);
        }
        if (key()['value'] !== $value) {
            throw new Failure('preview_key_changed', 409);
        }
        return ['schema' => 'np-preview-key-state-v1', 'key_id' => $value['key_id']];
    } catch (\Throwable $failure) {
        return error($failure);
    } finally {
        wp_cache_delete(KEY_OPTION, 'options');
        wp_cache_delete('alloptions', 'options');
        $wpdb->suppress_errors($previous);
    }
}

function install_key() {
    return replace_key(true);
}

function rotate_key() {
    return current_user_can('manage_options') ? replace_key(false) :
        error(new Failure('preview_forbidden', 403));
}

function validate_request($request) {
    if (!keys_equal($request, ['actor', 'base', 'content_digest', 'post', 'revision', 'schema',
            'site', 'work_operation', 'writer_epoch']) || $request['schema'] !== 'np-preview-request-v1' ||
        !is_string($request['site']) || !preg_match('/^np-home-sha256:[a-f0-9]{64}$/D', $request['site']) ||
        !is_int($request['actor']) || $request['actor'] < 1 || $request['actor'] !== get_current_user_id() ||
        !is_int($request['post']) || $request['post'] < 1 ||
        !is_int($request['writer_epoch']) || $request['writer_epoch'] < 1 ||
        !is_int($request['revision']) || $request['revision'] < 1 ||
        !is_string($request['work_operation']) || !preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $request['work_operation']) ||
        !is_string($request['base']) || !preg_match('/^np-native-state-v1:sha256:[a-f0-9]{64}$/D', $request['base']) ||
        !is_string($request['content_digest']) || !preg_match('/^np-content-v2:sha256:[a-f0-9]{64}$/D', $request['content_digest'])) {
        throw new Failure('preview_invalid', 422);
    }
}

function prepared($request) {
    validate_request($request);
    $site = $request['site'];
    $post_id = $request['post'];
    $current = checked(\NotePress\PairedWork\read_work($site, $post_id));
    if (!current_user_can('publish_posts') || !current_user_can('publish_post', $post_id)) {
        throw new Failure('preview_forbidden', 403);
    }
    if ($current['authority']['state'] !== 'active' || $current['comparison'] !== 'matches' ||
        $current['authority']['writer_epoch'] !== $request['writer_epoch'] ||
        $current['work']['revision'] !== $request['revision'] ||
        $current['work']['operation_id'] !== $request['work_operation'] ||
        $current['current']['fingerprint'] !== $request['base'] ||
        $current['work']['content_digest'] !== $request['content_digest']) {
        throw new Failure('preview_stale', 409);
    }
    $input = \NotePress\Publication\input($current['work']['content']);
    $first = checked(\NotePress\Content\prepare($site, $post_id, $input));
    $second = checked(\NotePress\Content\prepare($site, $post_id, $input));
    $again = checked(\NotePress\PairedWork\read_work($site, $post_id));
    if (encode($current) !== encode($again) || encode($first) !== encode($second) ||
        $first['content_digest'] !== $request['content_digest'] ||
        encode($first['content']) !== encode($current['work']['content']) ||
        !current_user_can('publish_posts') || !current_user_can('publish_post', $post_id)) {
        throw new Failure('preview_stale', 409);
    }
    return $first['content'];
}

function configuration($content) {
    $urls = array_map(static fn($media) => $media->source->url, $content->media);
    sort($urls, SORT_STRING);
    return ['schema' => 'np-preview-display-v1', 'scripts' => 'none', 'navigation' => 'disabled',
        'frames' => 'none', 'connections' => 'none', 'image_urls' => array_values(array_unique($urls)),
        'math' => 'mathml', 'assets' => []];
}

function sign($claims, $key) {
    $encoded = rtrim(strtr(base64_encode(encode($claims)), '+/', '-_'), '=');
    $message = 'np-preview-v1.' . $encoded;
    return $message . '.' . hash_hmac('sha256', $message, hex2bin($key['secret']));
}

function decode_claims($payload) {
    $bytes = base64_decode(strtr($payload, '-_', '+/'), true);
    if ($bytes === false || rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=') !== $payload) {
        throw new Failure('preview_invalid', 422);
    }
    $claims = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
    if (!keys_equal($claims, ['actor', 'base', 'configuration_hash', 'configuration_version', 'content_digest',
            'expires_at', 'formulas_hash', 'html_hash', 'issued_at', 'key_id', 'post', 'render_version',
            'revision', 'route', 'schema', 'site', 'ticket_id', 'work_operation', 'writer_epoch']) ||
        encode($claims) !== $bytes || $claims['schema'] !== 'np-preview-claims-v1' ||
        !is_string($claims['ticket_id']) || !preg_match('/^[a-f0-9]{64}$/D', $claims['ticket_id']) ||
        !is_int($claims['issued_at']) || !is_int($claims['expires_at']) || $claims['issued_at'] < 1 ||
        $claims['expires_at'] !== $claims['issued_at'] + LIFETIME) {
        throw new Failure('preview_invalid', 422);
    }
    return $claims;
}

function issue($request, &$display_content = null) {
    global $wpdb;
    $previous = $wpdb->suppress_errors(true);
    try {
        $key = key();
        $content = prepared($request);
        $configuration = configuration($content);
        $now = time();
        $claims = $request;
        $claims['schema'] = 'np-preview-claims-v1';
        $claims += ['key_id' => $key['value']['key_id'], 'ticket_id' => bin2hex(random_bytes(32)),
            'html_hash' => hash('sha256', $content->html),
            'formulas_hash' => hash('sha256', encode($content->formulas)),
            'render_version' => $content->render_version, 'configuration_version' => $configuration['schema'],
            'configuration_hash' => hash('sha256', encode($configuration)),
            'route' => '/notepress/v1/posts/' . $request['post'] . '/publish',
            'issued_at' => $now, 'expires_at' => $now + LIFETIME];
        if (key() !== $key) {
            throw new Failure('preview_key_changed', 409);
        }
        $display_content = $content;
        return ['schema' => 'np-preview-v1', 'receipt' => sign($claims, $key['value']),
            'claims' => $claims, 'html' => $content->html, 'formulas' => $content->formulas,
            'configuration' => $configuration, 'write_authorized' => false];
    } catch (\Throwable $failure) {
        return $failure instanceof \NotePress\PairedWork\ValidationFailure ? $failure->error : error($failure);
    } finally {
        $wpdb->suppress_errors($previous);
    }
}

function verify($request, $receipt) {
    global $wpdb;
    $previous = $wpdb->suppress_errors(true);
    try {
        validate_request($request);
        if (!is_string($receipt) || strlen($receipt) > 8192 ||
            !preg_match('/^np-preview-v1\.([A-Za-z0-9_-]+)\.([a-f0-9]{64})$/D', $receipt, $parts)) {
            throw new Failure('preview_invalid', 422);
        }
        $key = key();
        $message = 'np-preview-v1.' . $parts[1];
        if (!hash_equals(hash_hmac('sha256', $message, hex2bin($key['value']['secret'])), $parts[2])) {
            throw new Failure('preview_invalid', 422);
        }
        $claims = decode_claims($parts[1]);
        if ($claims['key_id'] !== $key['value']['key_id'] || $claims['issued_at'] > time() ||
            time() >= $claims['expires_at']) {
            throw new Failure('preview_invalid', 422);
        }
        foreach ($request as $field => $value) {
            if ($field !== 'schema' && $claims[$field] !== $value) {
                throw new Failure('preview_stale', 409);
            }
        }
        $content = prepared($request);
        $configuration = configuration($content);
        if ($claims['html_hash'] !== hash('sha256', $content->html) ||
            $claims['formulas_hash'] !== hash('sha256', encode($content->formulas)) ||
            $claims['render_version'] !== $content->render_version ||
            $claims['configuration_version'] !== $configuration['schema'] ||
            $claims['configuration_hash'] !== hash('sha256', encode($configuration)) ||
            $claims['route'] !== '/notepress/v1/posts/' . $request['post'] . '/publish' ||
            key() !== $key || time() >= $claims['expires_at']) {
            throw new Failure('preview_stale', 409);
        }
        return ['schema' => 'np-verified-preview-v1', 'claims' => $claims,
            'receipt_hash' => hash('sha256', $receipt), 'write_authorized' => false];
    } catch (\Throwable $failure) {
        return $failure instanceof \NotePress\PairedWork\ValidationFailure ? $failure->error : error($failure);
    } finally {
        $wpdb->suppress_errors($previous);
    }
}

function tickets_table() {
    global $wpdb;
    return $wpdb->prefix . 'notepress_preview_tickets';
}

function require_tickets_schema() {
    global $wpdb;
    $table = tickets_table();
    $engines = \NotePress\Storage\row($wpdb->prepare("SELECT COUNT(*) AS total FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_NAME IN (%s,%s)", $table, $wpdb->options));
    if (!$engines || (int) $engines['total'] !== 2) {
        throw new Failure('preview_storage_unavailable', 503);
    }
    foreach ([[$table, 'PRIMARY', ['ticket_id']], [$table, 'publication_operation', ['actor_id', 'operation_id']],
        [$wpdb->options, 'option_name', ['option_name']]] as [$name, $index, $columns]) {
        $rows = \NotePress\Snapshot\rows($wpdb->prepare("SHOW INDEX FROM $name WHERE Key_name=%s", $index));
        if (array_column($rows, 'Column_name') !== $columns ||
            array_unique(array_column($rows, 'Non_unique')) !== ['0']) {
            throw new Failure('preview_schema_mismatch', 503);
        }
    }
    $column = \NotePress\Storage\row("SHOW COLUMNS FROM $table WHERE Field='receipt'");
    if (!$column || $column['Type'] !== 'varbinary(8192)') {
        throw new Failure('preview_schema_mismatch', 503);
    }
}

function install_schema() {
    global $wpdb;
    $previous = $wpdb->suppress_errors(true);
    try {
        \NotePress\Storage\require_idle_connection();
        $table = tickets_table();
        sql("CREATE TABLE IF NOT EXISTS $table (
            ticket_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            site_binding VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            actor_id BIGINT UNSIGNED NOT NULL,
            post_id BIGINT UNSIGNED NOT NULL,
            operation_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            receipt VARBINARY(8192) NOT NULL,
            PRIMARY KEY (ticket_id),
            UNIQUE KEY publication_operation (actor_id,operation_id)
        ) ENGINE=InnoDB " . $wpdb->get_charset_collate());
        require_tickets_schema();
        return true;
    } catch (\Throwable $failure) {
        return error($failure);
    } finally {
        $wpdb->suppress_errors($previous);
    }
}

function consume_publication($request, $work, $hash) {
    global $wpdb;
    if (!$wpdb instanceof \NotePress\Storage\TransactionDatabase ||
        \NotePress\Storage\connection_in_transaction() !== true) {
        throw new Failure('preview_transaction_required', 503);
    }
    require_tickets_schema();
    if (sql($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", KEY_OPTION)) !== 1) {
        throw new Failure('preview_key_unavailable', 503);
    }
    $binding = ['schema' => 'np-preview-request-v1', 'site' => $request['site'], 'actor' => $request['actor'],
        'post' => $request['post'], 'writer_epoch' => $work['writer_epoch'], 'revision' => $work['revision'],
        'work_operation' => $work['operation_id'], 'base' => $request['base'],
        'content_digest' => $request['expected_content_digest']];
    $verified = checked(verify($binding, $request['preview_receipt']));
    $table = tickets_table();
    $ticket = $verified['claims']['ticket_id'];
    if (\NotePress\Storage\row($wpdb->prepare("SELECT ticket_id FROM $table WHERE ticket_id=%s FOR UPDATE", $ticket))) {
        throw new Failure('preview_ticket_used', 409);
    }
    sql($wpdb->prepare("INSERT INTO $table (ticket_id,site_binding,actor_id,post_id,operation_id,request_hash,receipt)
        VALUES (%s,%s,%d,%d,%s,%s,%s)", $ticket, $request['site'], $request['actor'], $request['post'],
        $request['operation_id'], $hash, $request['preview_receipt']));
    return $verified;
}

function publication_receipt($result, $input) {
    global $wpdb;
    require_tickets_schema();
    if (!is_string($result['preview_ticket']) || !preg_match('/^[a-f0-9]{64}$/D', $result['preview_ticket']) ||
        !is_string($result['preview_receipt_hash']) || !preg_match('/^[a-f0-9]{64}$/D', $result['preview_receipt_hash'])) {
        throw new Failure('operation_result_unavailable', 409);
    }
    $stored = \NotePress\Storage\row($wpdb->prepare("SELECT * FROM " . tickets_table() . " WHERE ticket_id=%s",
        $result['preview_ticket']));
    if (!$stored || $stored['ticket_id'] !== $result['preview_ticket'] ||
        $stored['site_binding'] !== $input['site'] ||
        \NotePress\Snapshot\integer($stored['actor_id']) !== $input['actor'] ||
        \NotePress\Snapshot\integer($stored['post_id']) !== $input['post'] ||
        $stored['operation_id'] !== $result['operation_id'] || $stored['request_hash'] !== $result['request_hash'] ||
        !is_string($stored['receipt']) || strlen($stored['receipt']) > 8192 ||
        !preg_match('/^np-preview-v1\.([A-Za-z0-9_-]+)\.([a-f0-9]{64})$/D', $stored['receipt'], $parts) ||
        hash('sha256', $stored['receipt']) !== $result['preview_receipt_hash']) {
        throw new Failure('operation_result_unavailable', 409);
    }
    $claims = decode_claims($parts[1]);
    foreach (['site', 'actor', 'post', 'writer_epoch', 'revision', 'base', 'content_digest'] as $field) {
        if ($claims[$field] !== $input[$field]) {
            throw new Failure('operation_result_unavailable', 409);
        }
    }
    if ($claims['ticket_id'] !== $stored['ticket_id'] || $claims['work_operation'] !== $input['operation_id'] ||
        !is_string($claims['key_id']) || !preg_match('/^[a-f0-9]{32}$/D', $claims['key_id']) ||
        $claims['html_hash'] !== hash('sha256', $input['content']->html) ||
        $claims['formulas_hash'] !== hash('sha256', encode($input['content']->formulas)) ||
        $claims['render_version'] !== $input['content']->render_version ||
        !is_string($claims['configuration_version']) || $claims['configuration_version'] !== 'np-preview-display-v1' ||
        !is_string($claims['configuration_hash']) || !preg_match('/^[a-f0-9]{64}$/D', $claims['configuration_hash']) ||
        $claims['route'] !== '/notepress/v1/posts/' . $input['post'] . '/publish') {
        throw new Failure('operation_result_unavailable', 409);
    }
    return $stored['receipt'];
}

function before_commit($qualification) {
    if (time() >= $qualification['claims']['expires_at']) {
        throw new Failure('preview_expired', 409);
    }
    if (!current_user_can('publish_posts') || !current_user_can('publish_post', $qualification['claims']['post'])) {
        throw new Failure('preview_forbidden', 403);
    }
}
