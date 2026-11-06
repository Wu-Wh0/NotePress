<?php

namespace NotePress\PairedWork;

use NotePress\Storage\Failure;
use function NotePress\Storage\{authorize, encode, error, row, sql};

defined('ABSPATH') || exit;

final class ValidationFailure extends \RuntimeException {
    public function __construct(public \WP_Error $error) {}
}

function checked($result) {
    if (is_wp_error($result)) {
        throw new ValidationFailure($result);
    }
    return $result;
}

function tables() {
    global $wpdb;
    return [
        'articles' => $wpdb->prefix . 'notepress_articles',
        'versions' => $wpdb->prefix . 'notepress_versions',
        'references' => $wpdb->prefix . 'notepress_references',
    ];
}

function require_schema() {
    global $wpdb;
    $tables = tables();
    $names = array_merge([$wpdb->posts, $wpdb->postmeta, $wpdb->terms,
        $wpdb->term_taxonomy, $wpdb->term_relationships, \NotePress\Storage\table()], array_values($tables));
    $placeholders = implode(',', array_fill(0, count($names), '%s'));
    $engines = row($wpdb->prepare(
        "SELECT COUNT(*) AS total FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_NAME IN ($placeholders)", ...$names
    ));
    if (!$engines || (int) $engines['total'] !== count($names)) {
        throw new Failure('storage_unavailable', 503);
    }
    foreach ([
        [$tables['articles'], 'PRIMARY', ['post_id']],
        [$tables['versions'], 'PRIMARY', ['actor_id', 'operation_id']],
        [$tables['versions'], 'work_revision', ['post_id', 'writer_epoch', 'revision']],
        [$tables['references'], 'PRIMARY', ['post_id', 'writer_epoch', 'attachment_id']],
        [\NotePress\Storage\table(), 'PRIMARY', ['actor_id', 'operation_id']],
    ] as [$table, $name, $columns]) {
        $indexes = \NotePress\Snapshot\rows($wpdb->prepare("SHOW INDEX FROM $table WHERE Key_name=%s", $name));
        if (array_column($indexes, 'Column_name') !== $columns ||
            array_unique(array_column($indexes, 'Non_unique')) !== ['0']) {
            throw new Failure('schema_mismatch', 503);
        }
    }
    $payloads = \NotePress\Snapshot\rows("SHOW COLUMNS FROM {$tables['versions']} WHERE Field IN ('native_json','content_json')");
    if (count($payloads) !== 2 || array_unique(array_column($payloads, 'Type')) !== ['longblob']) {
        throw new Failure('schema_mismatch', 503);
    }
}

function install_schema() {
    global $wpdb;
    $previous = $wpdb->suppress_errors(true);
    try {
        if (is_multisite()) {
            throw new Failure('multisite_unsupported', 409);
        }
        \NotePress\Storage\require_idle_connection();
        $tables = tables();
        $charset = $wpdb->get_charset_collate();
        sql("CREATE TABLE IF NOT EXISTS {$tables['articles']} (
            post_id BIGINT UNSIGNED NOT NULL,
            site_binding VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            actor_id BIGINT UNSIGNED NOT NULL,
            writer_epoch BIGINT UNSIGNED NOT NULL,
            state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            revision BIGINT UNSIGNED NOT NULL,
            work_operation VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            reference_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            reference_count INT UNSIGNED NOT NULL,
            PRIMARY KEY (post_id)
        ) ENGINE=InnoDB $charset");
        sql("CREATE TABLE IF NOT EXISTS {$tables['versions']} (
            actor_id BIGINT UNSIGNED NOT NULL,
            operation_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            site_binding VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            post_id BIGINT UNSIGNED NOT NULL,
            writer_epoch BIGINT UNSIGNED NOT NULL,
            revision BIGINT UNSIGNED NOT NULL,
            native_base VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            content_digest VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            native_json LONGBLOB NOT NULL,
            content_json LONGBLOB NOT NULL,
            PRIMARY KEY (actor_id, operation_id),
            UNIQUE KEY work_revision (post_id, writer_epoch, revision)
        ) ENGINE=InnoDB $charset");
        sql("CREATE TABLE IF NOT EXISTS {$tables['references']} (
            post_id BIGINT UNSIGNED NOT NULL,
            writer_epoch BIGINT UNSIGNED NOT NULL,
            attachment_id BIGINT UNSIGNED NOT NULL,
            public_reference TINYINT UNSIGNED NOT NULL,
            work_reference TINYINT UNSIGNED NOT NULL,
            PRIMARY KEY (post_id, writer_epoch, attachment_id)
        ) ENGINE=InnoDB $charset");
        require_schema();
        return true;
    } catch (\Throwable $failure) {
        return error($failure);
    } finally {
        $wpdb->suppress_errors($previous);
    }
}

function keys_equal($value, $expected) {
    $keys = is_array($value) ? array_keys($value) : [];
    sort($keys, SORT_STRING);
    return $keys === $expected;
}

function request_hash($request) {
    if (($request['schema'] ?? null) === 'np-qualified-publication-request-v1') {
        $plain = $request;
        unset($plain['preview_receipt']);
        $plain['schema'] = 'np-work-request-v1';
        request_hash($plain);
        if ($plain['action'] !== 'publish-work' || !is_string($request['preview_receipt'] ?? null) ||
            strlen($request['preview_receipt']) > 8192 ||
            !preg_match('/^np-preview-v1\.[A-Za-z0-9_-]+\.[a-f0-9]{64}$/D', $request['preview_receipt'])) {
            throw new Failure('invalid_request', 422);
        }
        return hash('sha256', \NotePress\Snapshot\canonical((object) $request));
    }
    if (!keys_equal($request, ['action', 'actor', 'base', 'content', 'expected_content_digest', 'expected_epoch',
            'expected_revision', 'operation_id', 'post', 'schema', 'site']) ||
        $request['schema'] !== 'np-work-request-v1' ||
        !in_array($request['action'], ['adopt-work', 'save-work', 'release-work', 'publish-work', 'reconcile-work'], true) ||
        !is_string($request['site']) || !preg_match('/^np-home-sha256:[a-f0-9]{64}$/D', $request['site']) ||
        !is_int($request['actor']) || $request['actor'] < 1 ||
        !is_int($request['post']) || $request['post'] < 1 ||
        !is_string($request['operation_id']) || !preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $request['operation_id']) ||
        !is_string($request['base']) || !preg_match('/^np-native-state-v1:sha256:[a-f0-9]{64}$/D', $request['base']) ||
        !is_string($request['expected_content_digest']) ||
        !preg_match('/^np-content-v2:sha256:[a-f0-9]{64}$/D', $request['expected_content_digest']) ||
        !is_int($request['expected_epoch']) || $request['expected_epoch'] < 0 || $request['expected_epoch'] === PHP_INT_MAX ||
        !is_int($request['expected_revision']) || $request['expected_revision'] < 0 || $request['expected_revision'] === PHP_INT_MAX) {
        throw new Failure('invalid_request', 422);
    }
    $retained = in_array($request['action'], ['release-work', 'publish-work'], true);
    if ($retained) {
        if ($request['content'] !== null) {
            throw new Failure('invalid_request', 422);
        }
    } else {
        if (!keys_equal($request['content'], ['excerpt', 'markdown', 'terms', 'title']) ||
            !keys_equal($request['content']['terms'], ['category', 'post_tag'])) {
            throw new Failure('invalid_request', 422);
        }
        \NotePress\Storage\snapshot([
            'markdown' => $request['content']['markdown'], 'title' => $request['content']['title'],
            'excerpt' => $request['content']['excerpt'], 'terms' => [], 'media' => [],
        ]);
        $total = 0;
        foreach ($request['content']['terms'] as $ids) {
            if (!is_array($ids) || !array_is_list($ids)) {
                throw new Failure('invalid_request', 422);
            }
            $total += count($ids);
            foreach ($ids as $id) {
                if (!is_int($id) || $id < 1) {
                    throw new Failure('invalid_request', 422);
                }
            }
        }
        if ($total > 128) {
            throw new Failure('invalid_request', 422);
        }
    }
    $value = $request;
    if (!$retained) {
        $value['content'] = (object) $value['content'];
        $value['content']->terms = (object) $value['content']->terms;
    }
    return hash('sha256', \NotePress\Snapshot\canonical((object) $value));
}

function version($site, $post_id, $actor, $operation_id) {
    global $wpdb;
    $table = tables()['versions'];
    $stored = row($wpdb->prepare("SELECT * FROM $table WHERE actor_id=%d AND operation_id=%s", $actor, $operation_id));
    if (!$stored || $stored['site_binding'] !== $site || (int) $stored['post_id'] !== $post_id ||
        \NotePress\Snapshot\integer($stored['actor_id']) !== $actor ||
        \NotePress\Snapshot\integer($stored['writer_epoch']) < 1 ||
        \NotePress\Snapshot\integer($stored['revision']) < 1) {
        throw new Failure('version_unavailable', 409);
    }
    $content = json_decode($stored['content_json'], false, 32, JSON_THROW_ON_ERROR);
    $native = json_decode($stored['native_json'], false, 32, JSON_THROW_ON_ERROR);
    $content_keys = $content instanceof \stdClass ? get_object_vars($content) : null;
    if (!keys_equal($content_keys, ['domain', 'excerpt', 'formulas', 'html', 'markdown', 'media',
            'render_version', 'schema', 'terms', 'title']) ||
        $content->domain !== 'notepress-complete-content' || $content->schema !== 'np-content-v2' ||
        !$native instanceof \stdClass || ($native->domain ?? null) !== 'notepress-native-state' ||
        ($native->schema ?? null) !== 'np-native-state-v1' ||
        ($native->site ?? null) !== $site || ($native->post_id ?? null) !== $post_id ||
        $stored['content_digest'] !== 'np-content-v2:sha256:' . hash('sha256', \NotePress\Snapshot\canonical($content)) ||
        $stored['native_base'] !== 'np-native-state-v1:sha256:' . hash('sha256', \NotePress\Snapshot\canonical($native))) {
        throw new Failure('version_unavailable', 409);
    }
    return [
        'schema' => 'np-work-version-v1', 'site' => $site, 'post' => $post_id, 'actor' => $actor,
        'operation_id' => $operation_id, 'writer_epoch' => (int) $stored['writer_epoch'],
        'revision' => (int) $stored['revision'], 'base' => $stored['native_base'],
        'content_digest' => $stored['content_digest'], 'content' => $content, 'native' => $native,
    ];
}

function references($site, $post_id, $epoch, $work) {
    $entries = [];
    foreach (['public_reference' => $work['native']->media, 'work_reference' => $work['content']->media] as $role => $media) {
        foreach ($media as $item) {
            $id = \NotePress\Snapshot\integer($item->id);
            $entries[$id] ??= ['attachment_id' => $id, 'public_reference' => false, 'work_reference' => false];
            $entries[$id][$role] = true;
        }
    }
    ksort($entries, SORT_NUMERIC);
    $entries = array_values($entries);
    $manifest = (object) [
        'schema' => 'np-media-index-v1', 'site' => $site, 'post' => $post_id, 'writer_epoch' => $epoch,
        'base' => $work['base'], 'content_digest' => $work['content_digest'],
        'entries' => array_map(static fn($entry) => (object) $entry, $entries),
    ];
    return ['entries' => $entries, 'hash' => hash('sha256', \NotePress\Snapshot\canonical($manifest))];
}

function current_work($site, $post_id, $article) {
    if ($article && (int) $article['actor_id'] !== get_current_user_id()) {
        throw new Failure('owner_authority_unavailable', 409);
    }
    return authority_work($site, $post_id, $article);
}

function authority_work($site, $post_id, $article) {
    global $wpdb;
    $owner = \NotePress\Snapshot\owner($post_id);
    if (!$article) {
        if ($owner->managed) {
            throw new Failure('owner_authority_unavailable', 409);
        }
        return null;
    }
    $epoch = \NotePress\Snapshot\integer($article['writer_epoch']);
    $released = $article['state'] === 'released';
    $actor = \NotePress\Snapshot\integer($article['actor_id']);
    if ($article['site_binding'] !== $site || $actor < 1 ||
        !in_array($article['state'], ['active', 'released'], true) || $epoch < 1 ||
        ($released ? ($owner->managed || $epoch < 2) :
            (!$owner->managed || $owner->state !== 'active' || $owner->epoch !== $epoch))) {
        throw new Failure('owner_authority_unavailable', 409);
    }
    $work = version($site, $post_id, $actor, $article['work_operation']);
    $work_epoch = $released ? $epoch - 1 : $epoch;
    if ($work['writer_epoch'] !== $work_epoch || $work['revision'] !== \NotePress\Snapshot\integer($article['revision'])) {
        throw new Failure('version_unavailable', 409);
    }
    $index = references($site, $post_id, $work_epoch, $work);
    $table = tables()['references'];
    $actual = \NotePress\Snapshot\rows($wpdb->prepare(
        "SELECT attachment_id,public_reference,work_reference FROM $table
        WHERE post_id=%d AND writer_epoch=%d ORDER BY attachment_id", $post_id, $work_epoch
    ));
    foreach ($actual as &$entry) {
        $entry['attachment_id'] = \NotePress\Snapshot\integer($entry['attachment_id']);
        foreach (['public_reference', 'work_reference'] as $role) {
            if (!in_array($entry[$role], ['0', '1'], true)) {
                throw new Failure('reference_index_unavailable', 409);
            }
            $entry[$role] = $entry[$role] === '1';
        }
    }
    unset($entry);
    if ($actual !== $index['entries'] || $article['reference_hash'] !== $index['hash'] ||
        \NotePress\Snapshot\integer($article['reference_count']) !== count($actual)) {
        throw new Failure('reference_index_unavailable', 409);
    }
    return $work;
}

function media_reference($site, $post_id, $article, $attachment_id) {
    global $wpdb;
    if (!$article || $article['state'] !== 'active') {
        throw new Failure('reference_index_unavailable', 409);
    }
    $work = authority_work($site, $post_id, $article);
    $post = row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id));
    if (!$post || $post['post_type'] !== 'post' || !in_array($post['post_status'], ['draft', 'publish'], true) ||
        $post['post_password'] !== '' || (int) $post['post_author'] !== (int) $article['actor_id']) {
        throw new Failure('reference_index_unavailable', 409);
    }
    $first = \NotePress\Snapshot\observe($site, $post);
    $next_post = row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id));
    if ($next_post !== $post) {
        throw new Failure('reference_index_unavailable', 409);
    }
    $second = \NotePress\Snapshot\observe($site, $next_post);
    if (\NotePress\Snapshot\canonical($first) !== \NotePress\Snapshot\canonical($second) ||
        \NotePress\Snapshot\canonical(\NotePress\Snapshot\native_state($second)) !==
            \NotePress\Snapshot\canonical($work['native'])) {
        throw new Failure('reference_index_stale', 409);
    }
    $media = [];
    foreach ($work['content']->media as $item) {
        $media[\NotePress\Snapshot\integer($item->id)] = [];
    }
    $uploads = wp_get_upload_dir();
    if (!empty($uploads['error']) || \NotePress\Snapshot\canonical(\NotePress\Snapshot\media($media, 0, $uploads)) !==
        \NotePress\Snapshot\canonical($work['content']->media)) {
        throw new Failure('reference_index_stale', 409);
    }
    $index = references($site, $post_id, (int) $article['writer_epoch'], $work);
    return in_array($attachment_id, array_column($index['entries'], 'attachment_id'), true);
}

function media_owners() {
    global $wpdb;
    $table = tables()['articles'];
    $owners = \NotePress\Snapshot\rows(
        "SELECT post_id FROM $table WHERE state<>'released'
        UNION SELECT post_id FROM {$wpdb->postmeta}
        WHERE meta_key='_notepress_owner' ORDER BY post_id LIMIT 129"
    );
    if (count($owners) > 128) {
        throw new Failure('reference_index_budget', 503);
    }
    return array_map(static fn($owner) => \NotePress\Snapshot\integer($owner['post_id']), $owners);
}

function media_protected($attachment_id) {
    global $wpdb;
    static $active = false;
    if ($active) {
        throw new Failure('reference_check_reentrant', 409);
    }
    $active = true;
    try {
        require_schema();
        $started = hrtime(true);
        $site = \NotePress\site_binding()['id'];
        $owners = media_owners();
        $table = tables()['articles'];
        $observed = [];
        $referenced = false;
        foreach ($owners as $post_id) {
            if (hrtime(true) - $started > 3000000000) {
                throw new Failure('reference_index_budget', 503);
            }
            $article = row($wpdb->prepare("SELECT * FROM $table WHERE post_id=%d", $post_id));
            $referenced = media_reference($site, $post_id, $article, $attachment_id) || $referenced;
            $observed[$post_id] = $article;
        }
        if (media_owners() !== $owners) {
            throw new Failure('reference_index_unstable', 409);
        }
        foreach ($observed as $post_id => $article) {
            if (row($wpdb->prepare("SELECT * FROM $table WHERE post_id=%d", $post_id)) !== $article) {
                throw new Failure('reference_index_unstable', 409);
            }
        }
        if (hrtime(true) - $started > 3000000000) {
            throw new Failure('reference_index_budget', 503);
        }
        return $referenced;
    } finally {
        $active = false;
    }
}

function read_work($site, $post_id) {
    global $wpdb;
    try {
        if (!is_string($site) || !is_int($post_id) || $post_id < 1) {
            throw new Failure('invalid_request', 422);
        }
        authorize($site, row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id)));
        $table = tables()['articles'];
        $article = row($wpdb->prepare("SELECT * FROM $table WHERE post_id=%d", $post_id));
        $work = current_work($site, $post_id, $article);
        $native = checked(\NotePress\Snapshot\read_native_state($site, $post_id));
        $source = \NotePress\Publication\read_source($site, $post_id, $article, $native);
        if (row($wpdb->prepare("SELECT * FROM $table WHERE post_id=%d", $post_id)) !== $article ||
            encode(current_work($site, $post_id, $article)) !== encode($work)) {
            throw new Failure('work_unstable', 409);
        }
        return [
            'schema' => 'np-work-state-v1', 'site' => $site, 'actor' => get_current_user_id(), 'post' => $post_id,
            'authority' => ['state' => $article ? $article['state'] : 'unmanaged',
                'writer_epoch' => $article ? \NotePress\Snapshot\integer($article['writer_epoch']) : 0,
                'revision' => $article ? \NotePress\Snapshot\integer($article['revision']) : 0],
            'work' => $work, 'current' => $native,
            'comparison' => !$work ? 'baseline-required' : ($work['base'] === $native['fingerprint'] ? 'matches' : 'changed'),
            'public_source' => $source, 'write_authorized' => false,
        ];
    } catch (ValidationFailure $failure) {
        return $failure->error;
    } catch (\Throwable $failure) {
        return error($failure);
    }
}

function operation_result($entry, $site, $post_id, $operation_id, $request_hash) {
    if (!$entry) {
        throw new Failure('pending', 503);
    }
    \NotePress\Storage\require_operation_request($entry, $request_hash);
    if ($entry['site_binding'] !== $site || (int) $entry['post_id'] !== $post_id ||
        (int) $entry['actor_id'] !== get_current_user_id() || $entry['operation_id'] !== $operation_id) {
        throw new Failure('operation_binding_conflict', 409);
    }
    if ($entry['state'] !== 'complete') {
        throw new Failure('pending', 503);
    }
    $result = json_decode($entry['result_json'], true, 32, JSON_THROW_ON_ERROR);
    if (in_array($result['schema'] ?? null, ['np-media-upload-result-v1', 'np-media-abandoned-result-v1'], true)) {
        return \NotePress\MediaUpload\validate_result(
            json_decode($entry['result_json'], false, 32, JSON_THROW_ON_ERROR),
            $site, $post_id, $operation_id, $request_hash);
    }
    if (($result['schema'] ?? null) === 'np-operation-refusal-v1') {
        if (!keys_equal($result, ['action', 'actor', 'operation_id', 'outcome', 'post', 'reason',
                'request_hash', 'schema', 'site']) ||
            $result['outcome'] !== 'not-committed' || $result['site'] !== $site ||
            $result['actor'] !== get_current_user_id() || $result['post'] !== $post_id ||
            $result['operation_id'] !== $operation_id || $result['request_hash'] !== $request_hash ||
            !(($post_id === 0 && $result['action'] === 'create-draft') ||
                ($post_id > 0 && in_array($result['action'],
                    ['adopt-work', 'save-work', 'reconcile-work', 'release-work', 'publish-work'], true))) ||
            !is_string($result['reason']) || !preg_match('/^[a-z][a-z0-9_]{0,95}$/D', $result['reason'])) {
            throw new Failure('operation_result_unavailable', 409);
        }
        return $result;
    }
    if (($result['schema'] ?? null) === 'np-draft-result-v1') {
        return \NotePress\Drafts\validate_result(
            json_decode($entry['result_json'], false, 32, JSON_THROW_ON_ERROR),
            $site, $post_id, $operation_id, $request_hash);
    }
    if (in_array($result['schema'] ?? null, ['np-publication-result-v1', 'np-qualified-publication-result-v1'], true)) {
        return \NotePress\Publication\validate_result($result, $site, $post_id, $operation_id, $request_hash);
    }
    if (($result['schema'] ?? null) === 'np-reconciliation-result-v1') {
        if (!keys_equal($result, ['action', 'actor', 'base', 'content_digest', 'input_base', 'input_operation',
                'operation_id', 'post', 'request_hash', 'revision', 'schema', 'site', 'writer_epoch']) ||
            $result['action'] !== 'reconcile-work' || $result['operation_id'] !== $operation_id ||
            $result['request_hash'] !== $request_hash || !is_string($result['input_operation'])) {
            throw new Failure('operation_result_unavailable', 409);
        }
        $work = version($site, $post_id, get_current_user_id(), $operation_id);
        $input = version($site, $post_id, get_current_user_id(), $result['input_operation']);
        foreach (['site', 'actor', 'post', 'operation_id', 'base', 'content_digest', 'writer_epoch', 'revision'] as $key) {
            if ($result[$key] !== $work[$key]) {
                throw new Failure('operation_result_unavailable', 409);
            }
        }
        if ($input['revision'] === PHP_INT_MAX || $work['revision'] !== $input['revision'] + 1 ||
            $work['writer_epoch'] !== $input['writer_epoch'] || $result['input_base'] !== $input['base'] ||
            $work['base'] === $input['base']) {
            throw new Failure('operation_result_unavailable', 409);
        }
        return $result;
    }
    if (($result['schema'] ?? null) === 'np-owner-result-v1') {
        if (!keys_equal($result, ['action', 'actor', 'base', 'content_digest', 'operation_id', 'post',
                'request_hash', 'revision', 'schema', 'site', 'state', 'work_epoch', 'work_operation', 'writer_epoch']) ||
            $result['action'] !== 'release-work' || $result['state'] !== 'released' ||
            $result['operation_id'] !== $operation_id || $result['request_hash'] !== $request_hash ||
            !is_string($result['work_operation'])) {
            throw new Failure('operation_result_unavailable', 409);
        }
        $work = version($site, $post_id, get_current_user_id(), $result['work_operation']);
        foreach (['site', 'actor', 'post', 'content_digest', 'revision'] as $key) {
            if ($result[$key] !== $work[$key]) {
                throw new Failure('operation_result_unavailable', 409);
            }
        }
        if ($work['writer_epoch'] === PHP_INT_MAX || $result['work_epoch'] !== $work['writer_epoch'] ||
            $result['writer_epoch'] !== $work['writer_epoch'] + 1 ||
            request_hash([
                'schema' => 'np-work-request-v1', 'action' => 'release-work', 'site' => $site,
                'actor' => $work['actor'], 'post' => $post_id, 'operation_id' => $operation_id,
                'expected_epoch' => $work['writer_epoch'], 'expected_revision' => $work['revision'],
                'expected_content_digest' => $work['content_digest'], 'base' => $result['base'], 'content' => null,
            ]) !== $request_hash) {
            throw new Failure('operation_result_unavailable', 409);
        }
        return $result;
    }
    if (!keys_equal($result, ['action', 'actor', 'base', 'content_digest', 'operation_id', 'post',
            'request_hash', 'revision', 'schema', 'site', 'writer_epoch']) ||
        $result['schema'] !== 'np-work-result-v1' ||
        !in_array($result['action'], ['adopt-work', 'save-work'], true)) {
        throw new Failure('operation_schema_unsupported', 409);
    }
    $work = version($site, $post_id, get_current_user_id(), $operation_id);
    foreach (['site', 'actor', 'post', 'operation_id', 'base', 'content_digest', 'writer_epoch', 'revision'] as $key) {
        if ($result[$key] !== $work[$key]) {
            throw new Failure('operation_result_unavailable', 409);
        }
    }
    if ($result['request_hash'] !== $request_hash) {
        throw new Failure('operation_payload_conflict', 409);
    }
    return $result;
}

const TERMINAL_RESULTS = [
    'adopt-work' => ['np-work-result-v1'],
    'save-work' => ['np-work-result-v1'],
    'reconcile-work' => ['np-reconciliation-result-v1'],
    'release-work' => ['np-owner-result-v1'],
    'publish-work' => ['np-publication-result-v1', 'np-qualified-publication-result-v1'],
];

function terminal_input($request) {
    if (!keys_equal($request, ['action', 'actor', 'operation_id', 'post', 'request_hash', 'schema', 'site']) ||
        $request['schema'] !== 'np-operation-end-request-v1' ||
        !is_string($request['action']) || !isset(TERMINAL_RESULTS[$request['action']]) ||
        !is_string($request['site']) || $request['site'] !== \NotePress\site_binding()['id'] ||
        !is_int($request['actor']) || $request['actor'] < 1 || $request['actor'] > 9007199254740991 ||
        $request['actor'] !== get_current_user_id() ||
        !is_int($request['post']) || $request['post'] < 1 || $request['post'] > 9007199254740991 ||
        !is_string($request['operation_id']) || !preg_match('/\A[A-Za-z0-9._:-]{1,64}\z/', $request['operation_id']) ||
        !is_string($request['request_hash']) || !preg_match('/\A[a-f0-9]{64}\z/', $request['request_hash'])) {
        throw new Failure('invalid_request', 422);
    }
    checked(\NotePress\authenticate());
}

function terminal_result($entry, $request) {
    $result = operation_result($entry, $request['site'], $request['post'],
        $request['operation_id'], $request['request_hash']);
    if (($result['action'] ?? null) !== $request['action'] ||
        ($result['schema'] !== 'np-operation-refusal-v1' &&
            !in_array($result['schema'], TERMINAL_RESULTS[$request['action']], true))) {
        throw new Failure('operation_schema_unsupported', 409);
    }
    return ['schema' => 'np-operation-terminal-v1', 'site' => $request['site'],
        'actor' => $request['actor'], 'post' => $request['post'], 'action' => $request['action'],
        'operation_id' => $request['operation_id'], 'request_hash' => $request['request_hash'],
        'outcome' => $result['schema'] === 'np-operation-refusal-v1' ? 'not-committed' : 'committed',
        'result_schema' => $result['schema']];
}

function read_terminal($request) {
    global $wpdb;
    try {
        terminal_input($request);
        require_schema();
        $table = \NotePress\Storage\table();
        return terminal_result(row($wpdb->prepare(
            "SELECT * FROM $table WHERE actor_id=%d AND operation_id=%s",
            $request['actor'], $request['operation_id'])), $request);
    } catch (ValidationFailure $failure) {
        return $failure->error;
    } catch (\Throwable $failure) {
        return error($failure);
    }
}

function end_operation($request) {
    global $wpdb;
    $original = $wpdb;
    $previous = $original->suppress_errors(true);
    $scoped = null;
    $transaction = false;
    $commit_attempted = false;
    $result = null;
    try {
        terminal_input($request);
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
        require_schema();
        sql('SET SESSION innodb_lock_wait_timeout=3');
        sql('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        sql('START TRANSACTION');
        $transaction = true;
        $table = \NotePress\Storage\table();
        $inserted = sql($wpdb->prepare(
            "INSERT IGNORE INTO $table (actor_id,operation_id,site_binding,post_id,request_hash,state)
            VALUES (%d,%s,%s,%d,%s,'pending')", $request['actor'], $request['operation_id'],
            $request['site'], $request['post'], $request['request_hash'])) === 1;
        $entry = row($wpdb->prepare("SELECT * FROM $table WHERE actor_id=%d AND operation_id=%s FOR UPDATE",
            $request['actor'], $request['operation_id']));
        $permissions = \NotePress\Storage\require_current_permissions();
        if (!current_user_can('edit_posts')) {
            throw new Failure('binding_forbidden', 403);
        }
        \NotePress\Storage\require_operation_request($entry, $request['request_hash']);
        if (!$entry || $entry['site_binding'] !== $request['site'] ||
            (int) $entry['post_id'] !== $request['post'] ||
            (int) $entry['actor_id'] !== $request['actor'] || $entry['operation_id'] !== $request['operation_id']) {
            throw new Failure('operation_binding_conflict', 409);
        }
        if ($inserted) {
            if ($entry['state'] !== 'pending' || $entry['result_json'] !== null) {
                throw new Failure('operation_result_unavailable', 409);
            }
            $proof = $request;
            $proof['schema'] = 'np-operation-refusal-v1';
            $proof['outcome'] = 'not-committed';
            $proof['reason'] = 'author_ended_operation';
            if (sql($wpdb->prepare(
                "UPDATE $table SET state='complete',result_json=%s WHERE actor_id=%d AND operation_id=%s AND state='pending'",
                encode($proof), $request['actor'], $request['operation_id'])) !== 1) {
                throw new Failure('operation_result_unavailable', 409);
            }
            $entry = row($wpdb->prepare("SELECT * FROM $table WHERE actor_id=%d AND operation_id=%s",
                $request['actor'], $request['operation_id']));
        }
        $result = terminal_result($entry, $request);
        \NotePress\Storage\require_current_permissions($permissions);
        if (!current_user_can('edit_posts')) {
            throw new Failure('binding_forbidden', 403);
        }
        $commit_attempted = true;
        sql('COMMIT');
        $transaction = false;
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
        $result = $commit_attempted ? error(new Failure('pending', 503)) :
            ($failure instanceof ValidationFailure ? $failure->error : error($failure));
    } finally {
        $wpdb = $original;
        try {
            if ($scoped && $scoped->ready && !$scoped->close()) {
                $result = error(new Failure('pending', 503));
            }
        } catch (\Throwable $close_failure) {
            $result = error(new Failure('pending', 503));
        }
        $original->suppress_errors($previous);
    }
    if (!is_wp_error($result)) {
        $readback = read_terminal($request);
        if (is_wp_error($readback) || $readback !== $result) {
            return error(new Failure('pending', 503));
        }
    }
    return $result;
}

function read_operation($site, $post_id, $operation_id, $request_hash) {
    global $wpdb;
    try {
        if (!is_string($site) || !is_int($post_id) || $post_id < 1 ||
            !is_string($operation_id) || !preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $operation_id) ||
            !is_string($request_hash) || !preg_match('/^[a-f0-9]{64}$/D', $request_hash)) {
            throw new Failure('invalid_request', 422);
        }
        authorize($site, row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id)));
        $table = \NotePress\Storage\table();
        return operation_result(row($wpdb->prepare(
            "SELECT * FROM $table WHERE actor_id=%d AND operation_id=%s", get_current_user_id(), $operation_id
        )), $site, $post_id, $operation_id, $request_hash);
    } catch (\Throwable $failure) {
        return error($failure);
    }
}

function lock_resources($post_id, $native, $content) {
    global $wpdb;
    $media = [];
    $terms = [];
    $taxonomies = [];
    foreach ([$native, $content] as $manifest) {
        foreach ($manifest->media as $item) {
            $media[$item->id] = $item->id;
        }
        foreach ($manifest->terms as $term) {
            $terms[$term->term_id] = $term->term_id;
            $taxonomies[$term->term_taxonomy_id] = $term->term_taxonomy_id;
        }
    }
    foreach ([[$wpdb->posts, 'ID', $media], [$wpdb->terms, 'term_id', $terms],
        [$wpdb->term_taxonomy, 'term_taxonomy_id', $taxonomies]] as [$table, $key, $ids]) {
        if ($ids) {
            sort($ids, SORT_NUMERIC);
            sql("SELECT $key FROM $table WHERE $key IN (" . implode(',', $ids) . ") ORDER BY $key FOR UPDATE");
        }
    }
    if ($media) {
        sort($media, SORT_NUMERIC);
        sql("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id IN (" . implode(',', $media) . ') ORDER BY post_id,meta_id FOR UPDATE');
    }
    sql($wpdb->prepare(
        "SELECT term_taxonomy_id FROM {$wpdb->term_relationships} WHERE object_id=%d ORDER BY term_taxonomy_id FOR UPDATE", $post_id
    ));
}

function save_work($request, $settle_refusal = false) {
    global $wpdb;
    $original = $wpdb;
    $previous = $original->suppress_errors(true);
    $scoped = null;
    $transaction = false;
    $commit_attempted = false;
    $cache_ids = [];
    $core_attempted = false;
    $result = null;
    $qualification = null;
    $can_refuse = false;
    $refusal_committed = false;
    try {
        $request_hash = request_hash($request);
        if ($request['actor'] !== get_current_user_id()) {
            throw new Failure('binding_forbidden', 403);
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
        require_schema();
        sql('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        sql('START TRANSACTION');
        $transaction = true;
        $operations = \NotePress\Storage\table();
        $tables = tables();
        $inserted = sql($wpdb->prepare(
            ($settle_refusal ? 'INSERT IGNORE' : 'INSERT') .
            " INTO $operations (actor_id,operation_id,site_binding,post_id,request_hash,state)
            VALUES (%d,%s,%s,%d,%s,'pending')" .
            ($settle_refusal ? '' : ' ON DUPLICATE KEY UPDATE actor_id=actor_id'),
            $request['actor'], $request['operation_id'], $request['site'], $request['post'], $request_hash
        )) === 1;
        $entry = row($wpdb->prepare("SELECT * FROM $operations WHERE actor_id=%d AND operation_id=%s FOR UPDATE",
            $request['actor'], $request['operation_id']));
        \NotePress\Storage\require_operation_request($entry, $request_hash);
        if ($settle_refusal && $inserted && $entry['state'] === 'pending') {
            sql('SAVEPOINT notepress_original_operation');
            $can_refuse = true;
        }
        $post_id = $request['post'];
        $cache_ids[] = $post_id;
        $post = row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE", $post_id));
        $permissions = \NotePress\Storage\require_current_permissions();
        authorize($request['site'], $post);
        if ($entry['state'] === 'complete') {
            $result = operation_result($entry, $request['site'], $post_id, $request['operation_id'], $request_hash);
            sql('ROLLBACK');
            $transaction = false;
            if ($result['schema'] === 'np-operation-refusal-v1') {
                $result = error(new Failure($result['reason'], 409));
            }
        } else {
            sql($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id=%d ORDER BY meta_id FOR UPDATE", $post_id));
            $article = row($wpdb->prepare("SELECT * FROM {$tables['articles']} WHERE post_id=%d FOR UPDATE", $post_id));
            $existing = current_work($request['site'], $post_id, $article);
            $active = $article && $article['state'] === 'active';
            $release = $request['action'] === 'release-work';
            $publish = $request['action'] === 'publish-work';
            $reconcile = $request['action'] === 'reconcile-work';
            if (($active && $request['action'] === 'adopt-work') || (!$active && $request['action'] !== 'adopt-work')) {
                throw new Failure('adoption_required', 409);
            }
            if (($article ? \NotePress\Snapshot\integer($article['writer_epoch']) : 0) !== $request['expected_epoch']) {
                throw new Failure('epoch_conflict', 409);
            }
            if (($existing ? $existing['revision'] : 0) !== $request['expected_revision']) {
                throw new Failure('revision_conflict', 409);
            }
            if (!$active && \NotePress\Storage\work($post_id, $request['actor'])) {
                throw new Failure('legacy_work_requires_reconciliation', 409);
            }
            $native = checked(\NotePress\Snapshot\read_native_state($request['site'], $post_id));
            \NotePress\Publication\read_source($request['site'], $post_id, $article, $native);
            $content_input = $publish ? \NotePress\Publication\input($existing['content']) : $request['content'];
            if ($publish && $existing['content_digest'] !== $request['expected_content_digest']) {
                throw new Failure('content_conflict', 409);
            }
            $prepared = $release ? ['content' => $existing['content'], 'content_digest' => $existing['content_digest']] :
                checked(\NotePress\Content\prepare($request['site'], $post_id, $content_input));
            lock_resources($post_id, $native['snapshot'], $prepared['content']);
            $fresh_native = checked(\NotePress\Snapshot\read_native_state($request['site'], $post_id));
            $fresh_content = $release ? ['content' => $existing['content'], 'content_digest' => $existing['content_digest']] :
                checked(\NotePress\Content\prepare($request['site'], $post_id, $content_input));
            if (encode($native) !== encode($fresh_native) || encode($prepared) !== encode($fresh_content)) {
                throw new Failure('content_unstable', 409);
            }
            if ($prepared['content_digest'] !== $request['expected_content_digest']) {
                throw new Failure('content_conflict', 409);
            }
            if ($native['fingerprint'] !== $request['base'] ||
                (!$release && !$reconcile && $active && $existing['base'] !== $request['base'])) {
                throw new Failure('base_conflict', 409);
            }
            if ($reconcile && $existing['base'] === $request['base']) {
                throw new Failure('reconciliation_not_required', 409);
            }
            $epoch = $active && !$release ? $request['expected_epoch'] : $request['expected_epoch'] + 1;
            if ($release) {
                if (sql($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='_notepress_owner'", $post_id)) !== 1) {
                    throw new Failure('owner_authority_unavailable', 409);
                }
                sql($wpdb->prepare("UPDATE {$tables['articles']} SET state='released',writer_epoch=%d WHERE post_id=%d", $epoch, $post_id));
                $retained = current_work($request['site'], $post_id,
                    row($wpdb->prepare("SELECT * FROM {$tables['articles']} WHERE post_id=%d", $post_id)));
                if (encode($retained) !== encode($existing)) {
                    throw new Failure('write_readback_failed', 500);
                }
                $result = [
                    'schema' => 'np-owner-result-v1', 'action' => 'release-work', 'site' => $request['site'],
                    'actor' => $request['actor'], 'post' => $post_id, 'operation_id' => $request['operation_id'],
                    'request_hash' => $request_hash, 'writer_epoch' => $epoch, 'state' => 'released',
                    'work_epoch' => $existing['writer_epoch'], 'work_operation' => $existing['operation_id'],
                    'revision' => $existing['revision'], 'base' => $request['base'], 'content_digest' => $existing['content_digest'],
                ];
            } else {
                if ($publish) {
                    \NotePress\Publication\require_native_context();
                    if ($request['schema'] === 'np-qualified-publication-request-v1') {
                        $qualification = \NotePress\Preview\consume_publication($request, $existing, $request_hash);
                    }
                    $core_attempted = true;
                    $native = \NotePress\Publication\update_native($request['site'], $post_id, $prepared['content'], $native);
                }
                $revision = $active ? $request['expected_revision'] + 1 : 1;
                sql($wpdb->prepare(
                    "INSERT INTO {$tables['versions']} (actor_id,operation_id,site_binding,post_id,writer_epoch,
                    revision,native_base,content_digest,native_json,content_json) VALUES (%d,%s,%s,%d,%d,%d,%s,%s,%s,%s)",
                    $request['actor'], $request['operation_id'], $request['site'], $post_id, $epoch, $revision,
                    $native['fingerprint'], $prepared['content_digest'], encode($native['snapshot']), encode($prepared['content'])
                ));
                $work = version($request['site'], $post_id, $request['actor'], $request['operation_id']);
                $index = references($request['site'], $post_id, $epoch, $work);
                sql($wpdb->prepare("DELETE FROM {$tables['references']} WHERE post_id=%d AND writer_epoch=%d", $post_id, $epoch));
                foreach ($index['entries'] as $reference) {
                    sql($wpdb->prepare(
                        "INSERT INTO {$tables['references']} (post_id,writer_epoch,attachment_id,public_reference,work_reference)
                        VALUES (%d,%d,%d,%d,%d)", $post_id, $epoch, $reference['attachment_id'],
                        (int) $reference['public_reference'], (int) $reference['work_reference']
                    ));
                }
                if (!$active) {
                    sql($wpdb->prepare("INSERT INTO {$wpdb->postmeta} (post_id,meta_key,meta_value) VALUES (%d,'_notepress_owner',%s)",
                        $post_id, encode(['schema' => 'np-owner-v1', 'writer' => 'notepress', 'epoch' => $epoch, 'state' => 'active'])));
                }
                if (!$article) {
                    sql($wpdb->prepare(
                        "INSERT INTO {$tables['articles']} (post_id,site_binding,actor_id,writer_epoch,state,revision,
                        work_operation,reference_hash,reference_count) VALUES (%d,%s,%d,%d,'active',%d,%s,%s,%d)",
                        $post_id, $request['site'], $request['actor'], $epoch, $revision,
                        $request['operation_id'], $index['hash'], count($index['entries'])
                    ));
                } else {
                    sql($wpdb->prepare(
                        "UPDATE {$tables['articles']} SET state='active',writer_epoch=%d,revision=%d,work_operation=%s,reference_hash=%s,reference_count=%d WHERE post_id=%d",
                        $epoch, $revision, $request['operation_id'], $index['hash'], count($index['entries']), $post_id
                    ));
                }
                $readback = current_work($request['site'], $post_id,
                    row($wpdb->prepare("SELECT * FROM {$tables['articles']} WHERE post_id=%d", $post_id)));
                if (encode($readback) !== encode($work)) {
                    throw new Failure('write_readback_failed', 500);
                }
                $result = [
                    'schema' => 'np-work-result-v1', 'action' => $request['action'], 'site' => $request['site'],
                    'actor' => $request['actor'], 'post' => $post_id, 'operation_id' => $request['operation_id'],
                    'request_hash' => $request_hash, 'writer_epoch' => $epoch, 'revision' => $revision,
                    'base' => $native['fingerprint'], 'content_digest' => $prepared['content_digest'],
                ];
                if ($publish) {
                    $result['schema'] = 'np-publication-result-v1';
                    $result += ['input_base' => $existing['base'], 'input_operation' => $existing['operation_id'],
                        'render_version' => $prepared['content']->render_version, 'status' => 'publish',
                        'link' => $native['snapshot']->native->permalink];
                    if ($qualification) {
                        $result['schema'] = 'np-qualified-publication-result-v1';
                        $result += ['preview_ticket' => $qualification['claims']['ticket_id'],
                            'preview_receipt_hash' => $qualification['receipt_hash']];
                    }
                }
                if ($reconcile) {
                    $result['schema'] = 'np-reconciliation-result-v1';
                    $result += ['input_base' => $existing['base'], 'input_operation' => $existing['operation_id']];
                }
            }
            if (encode(checked(\NotePress\Snapshot\read_native_state($request['site'], $post_id))) !== encode($native)) {
                throw new Failure('write_readback_failed', 500);
            }
            sql($wpdb->prepare("UPDATE $operations SET state='complete',result_json=%s WHERE actor_id=%d AND operation_id=%s",
                encode($result), $request['actor'], $request['operation_id']));
            $recorded = row($wpdb->prepare("SELECT * FROM $operations WHERE actor_id=%d AND operation_id=%s",
                $request['actor'], $request['operation_id']));
            if (operation_result($recorded, $request['site'], $post_id, $request['operation_id'], $request_hash) !== $result) {
                throw new Failure('write_readback_failed', 500);
            }
            if ($publish) {
                \NotePress\Publication\store_pointer($post_id, $result);
                $source = \NotePress\Publication\read_source($request['site'], $post_id,
                    row($wpdb->prepare("SELECT * FROM {$tables['articles']} WHERE post_id=%d", $post_id)), $native);
                if (!$source || !$source['current'] || $source['operation'] !== $result) {
                    throw new Failure('write_readback_failed', 500);
                }
            }
            \NotePress\Storage\require_current_permissions($permissions);
            authorize($request['site'], row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id)));
            if ($publish) {
                \NotePress\Publication\require_native_context();
                if (!current_user_can('publish_post', $post_id)) {
                    throw new Failure('publication_forbidden', 403);
                }
            }
            if ($qualification) {
                \NotePress\Preview\before_commit($qualification);
            }
            $commit_attempted = true;
            sql('COMMIT');
            $transaction = false;
            if (read_operation($request['site'], $post_id, $request['operation_id'], $request_hash) !== $result) {
                throw new Failure('pending', 503);
            }
            if ($publish || $reconcile) {
                $current = read_work($request['site'], $post_id);
                $aligned = !is_wp_error($current) && ($publish ?
                    ($current['public_source'] && $current['public_source']['current'] &&
                        $current['public_source']['operation'] === $result) :
                    ($current['authority']['state'] === 'active' && $current['comparison'] === 'matches' &&
                        $current['work']['operation_id'] === $request['operation_id']));
                if (!$aligned) {
                    $result = new \WP_Error($publish ? 'notepress_publication_current_changed' : 'notepress_reconciliation_current_changed',
                        'Operation committed; current state needs reconciliation. Do not replay.',
                        ['status' => 409, 'outcome' => 'committed', 'operation' => $result]);
                }
            }
        }
    } catch (\Throwable $failure) {
        if ($transaction && $can_refuse && !$commit_attempted) {
            try {
                sql('ROLLBACK TO SAVEPOINT notepress_original_operation');
                if (!\NotePress\Storage\clear_caches($cache_ids) ||
                    ($core_attempted && !\NotePress\Publication\clear_cache())) {
                    throw new Failure('cleanup_failed', 503);
                }
                $reason = $failure instanceof Failure ? $failure->getMessage() : 'request_refused';
                if (!preg_match('/^[a-z][a-z0-9_]{0,95}$/D', $reason)) {
                    $reason = 'request_refused';
                }
                $proof = ['schema' => 'np-operation-refusal-v1', 'outcome' => 'not-committed',
                    'action' => $request['action'], 'site' => $request['site'], 'actor' => $request['actor'],
                    'post' => $request['post'], 'operation_id' => $request['operation_id'],
                    'request_hash' => $request_hash, 'reason' => $reason];
                if (sql($wpdb->prepare(
                    "UPDATE $operations SET state='complete',result_json=%s WHERE actor_id=%d AND operation_id=%s AND state='pending'",
                    encode($proof), $request['actor'], $request['operation_id']
                )) !== 1) {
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
        $result = $commit_attempted && !$refusal_committed ? new \WP_Error('notepress_internal_pending',
            'Outcome requires the original operation lookup; do not create a replacement.',
            ['status' => 503, 'outcome' => 'unknown']) :
            ($failure instanceof ValidationFailure ? $failure->error : error($failure));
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
            if (is_wp_error($result) && !$refusal_committed) {
                $result->add_data(array_merge($result->get_error_data() ?: [], ['cleanup_failed' => true]));
            } else {
                $result = new \WP_Error('notepress_internal_pending', 'Outcome requires operation lookup; cleanup failed.',
                    ['status' => 503, 'outcome' => 'unknown', 'cleanup_failed' => true]);
            }
        }
    }
    return $result;
}
