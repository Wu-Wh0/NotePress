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

function issue($request) {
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
        $bytes = base64_decode(strtr($parts[1], '-_', '+/'), true);
        if ($bytes === false || rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=') !== $parts[1]) {
            throw new Failure('preview_invalid', 422);
        }
        $claims = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
        if (!keys_equal($claims, ['actor', 'base', 'configuration_hash', 'configuration_version', 'content_digest',
                'expires_at', 'formulas_hash', 'html_hash', 'issued_at', 'key_id', 'post', 'render_version',
                'revision', 'route', 'schema', 'site', 'ticket_id', 'work_operation', 'writer_epoch']) ||
            encode($claims) !== $bytes || $claims['schema'] !== 'np-preview-claims-v1' ||
            $claims['key_id'] !== $key['value']['key_id'] ||
            !is_string($claims['ticket_id']) || !preg_match('/^[a-f0-9]{64}$/D', $claims['ticket_id']) ||
            !is_int($claims['issued_at']) || !is_int($claims['expires_at']) || $claims['issued_at'] < 1 ||
            $claims['issued_at'] > time() || $claims['expires_at'] !== $claims['issued_at'] + LIFETIME ||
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
