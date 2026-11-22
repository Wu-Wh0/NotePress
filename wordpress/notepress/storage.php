<?php

namespace NotePress\Storage;

defined('ABSPATH') || exit;

final class Failure extends \RuntimeException {}

final class TransactionDatabase extends \wpdb {
    private bool $connection_attempted = false;
    private bool $core_active = false;
    private bool $core_failed = false;

    public function core_write(callable $write) {
        if ($this->core_active || $this->core_failed) {
            throw new Failure('database_failed', 500);
        }
        $this->core_active = true;
        try {
            $result = $write();
            if ($this->core_failed) {
                throw new Failure('database_failed', 500);
            }
            return $result;
        } finally {
            $this->core_active = false;
        }
    }

    public function query($query) {
        if ($this->core_failed && $query !== 'ROLLBACK') {
            throw new Failure('database_failed', 500);
        }
        try {
            $result = parent::query($query);
            if ($this->core_active && ($result === false || $this->core_failed)) {
                throw new Failure('database_failed', 500);
            }
            return $result;
        } catch (\Throwable $failure) {
            if ($this->core_active) {
                $this->core_failed = true;
                try {
                    parent::close();
                } catch (\Throwable $close_failure) {
                }
                $this->dbh = null;
                $this->ready = false;
            }
            throw $failure;
        }
    }

    public function db_connect($allow_bail = true) {
        if ($this->connection_attempted) {
            return false;
        }
        $this->connection_attempted = true;
        return @parent::db_connect(false);
    }

    public function check_connection($allow_bail = true) {
        return false;
    }

    public function bail($message, $error_code = '500') {
        return false;
    }
}

function register_type() {
    register_post_type('notepress_work', [
        'public' => false, 'publicly_queryable' => false, 'exclude_from_search' => true,
        'show_ui' => false, 'show_in_rest' => false, 'show_in_nav_menus' => false,
        'query_var' => false, 'rewrite' => false, 'supports' => false,
        'can_export' => false, 'delete_with_user' => false, 'map_meta_cap' => false,
        'capabilities' => array_fill_keys(['edit_post', 'read_post', 'delete_post', 'edit_posts',
            'edit_others_posts', 'publish_posts', 'read_private_posts', 'create_posts'], 'do_not_allow'),
    ]);
}

function table() {
    global $wpdb;
    return $wpdb->prefix . 'notepress_operations';
}

function sql($query) {
    global $wpdb;
    $result = $wpdb->query($query);
    if ($result === false) {
        throw new Failure('database_failed', 500);
    }
    return $result;
}

function row($query) {
    global $wpdb;
    $result = $wpdb->get_row($query, ARRAY_A);
    if ($wpdb->last_error !== '') {
        throw new Failure('database_failed', 500);
    }
    return $result;
}

function connection_in_transaction(bool $require_autocommit = false): ?bool {
    global $wpdb;
    if (get_class($wpdb) !== 'wpdb' && !$wpdb instanceof TransactionDatabase) {
        throw new Failure('database_transport_unsupported', 503);
    }
    $connection = $wpdb->dbh;
    if (!$connection instanceof \mysqli) {
        throw new Failure('database_failed', 500);
    }
    try {
        $version = $connection->server_info;
        $mariadb = str_contains($version, '-MariaDB');
        if (!$mariadb && !preg_match('/^8\.0\.\d+(?:-0ubuntu[\d.]+)?$/D', $version)) {
            throw new Failure('database_transport_unsupported', 503);
        }
        $result = @$connection->query('SELECT @@session.autocommit' . ($mariadb ? ', @@session.in_transaction' : ''));
        $state = $result instanceof \mysqli_result ? $result->fetch_row() : null;
        if (!in_array($state[0] ?? null, [0, 1, '0', '1'], true)) {
            throw new Failure('database_failed', 500);
        }
        if ((int) $state[0] === 0 && ($require_autocommit || !$mariadb)) {
            return null;
        }
        if ($mariadb) {
            if (!in_array($state[1] ?? null, [0, 1, '0', '1'], true)) {
                throw new Failure('database_failed', 500);
            }
            return (int) $state[1] === 1;
        }

        $savepoint = 'notepress_probe_' . bin2hex(random_bytes(16));
        if (@$connection->query("SAVEPOINT $savepoint") !== true) {
            throw new Failure('database_failed', 500);
        }
        try {
            $released = @$connection->query("RELEASE SAVEPOINT $savepoint");
        } catch (\mysqli_sql_exception $failure) {
            $released = false;
        }
        if ($released === true) {
            return true;
        }
        if ($connection->errno === 1305 && $connection->sqlstate === '42000') {
            return false;
        }
        throw new Failure('database_failed', 500);
    } catch (\mysqli_sql_exception | \Error $failure) {
        throw new Failure('database_failed', 500);
    }
}

function require_idle_connection() {
    if (connection_in_transaction(true) !== false) {
        throw new Failure('transaction_context_unsupported', 409);
    }
}

function require_innodb() {
    global $wpdb;
    $count = row($wpdb->prepare(
        "SELECT COUNT(*) AS total FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_NAME IN (%s,%s,%s)",
        $wpdb->posts, $wpdb->postmeta, table()
    ));
    if (!$count || (int) $count['total'] !== 3) {
        throw new Failure('storage_unavailable', 503);
    }
}

function error($failure) {
    $code = $failure instanceof Failure ? $failure->getMessage() : 'unexpected_failure';
    return new \WP_Error('notepress_internal_' . $code, 'Internal work storage: ' . $code,
        ['status' => $failure instanceof Failure ? $failure->getCode() : 500]);
}

function install_schema() {
    global $wpdb;
    $previous = $wpdb->suppress_errors(true);
    try {
        if (is_multisite()) {
            throw new Failure('multisite_unsupported', 409);
        }
        require_idle_connection();
        $table = table();
        $charset = $wpdb->get_charset_collate();
        sql("CREATE TABLE IF NOT EXISTS $table (
            actor_id BIGINT UNSIGNED NOT NULL,
            operation_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            site_binding VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            post_id BIGINT UNSIGNED NOT NULL,
            request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            state VARCHAR(16) NOT NULL,
            result_json LONGTEXT NULL,
            PRIMARY KEY (actor_id, operation_id)
        ) ENGINE=InnoDB $charset");
        require_innodb();
        $indexes = $wpdb->get_results("SHOW INDEX FROM $table WHERE Key_name='PRIMARY'", ARRAY_A);
        if (array_column($indexes ?: [], 'Column_name') !== ['actor_id', 'operation_id']) {
            throw new Failure('schema_mismatch', 503);
        }
        return true;
    } catch (\Throwable $failure) {
        return error($failure);
    } finally {
        $wpdb->suppress_errors($previous);
    }
}

function encode($value) {
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

function require_current_permissions($expected = null) {
    global $wpdb, $wp_user_roles;
    $user = wp_get_current_user();
    $roles = wp_roles();
    $site = get_current_blog_id();
    $prefix = $wpdb->get_blog_prefix($site);
    if ($expected !== null && ($user->ID !== $expected['actor'] || $site !== $expected['site'])) {
        throw new Failure('permission_authority_changed', 409);
    }
    if (!$wpdb instanceof TransactionDatabase || is_multisite() ||
        connection_in_transaction() !== true ||
        get_class($user) !== 'WP_User' || get_class($roles) !== 'WP_Roles' ||
        !empty($wp_user_roles) || !$roles->use_db || !$user->ID ||
        $user->get_site_id() !== $site || $roles->get_site_id() !== $site ||
        $user->cap_key !== $prefix . 'capabilities' || $roles->role_key !== $prefix . 'user_roles') {
        throw new Failure('permission_context_unsupported', 503);
    }
    $engines = row($wpdb->prepare("SELECT COUNT(*) AS total FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_NAME IN (%s,%s,%s)",
        $wpdb->options, $wpdb->users, $wpdb->usermeta));
    if (!$engines || (int) $engines['total'] !== 3) {
        throw new Failure('permission_authority_unavailable', 503);
    }
    $definition = \NotePress\Snapshot\rows($wpdb->prepare(
        "SELECT option_id,option_value FROM {$wpdb->options} WHERE option_name=%s LIMIT 2 FOR UPDATE", $roles->role_key));
    $actor = row($wpdb->prepare("SELECT ID FROM {$wpdb->users} WHERE ID=%d FOR UPDATE", $user->ID));
    $nowait = $expected !== null && !str_contains($wpdb->dbh->server_info, '-MariaDB');
    try {
        $capabilities = \NotePress\Snapshot\rows($wpdb->prepare(
            "SELECT umeta_id,meta_key,meta_value FROM {$wpdb->usermeta} WHERE user_id=%d AND meta_key=%s ORDER BY umeta_id LIMIT 2 FOR UPDATE" .
                ($nowait ? ' NOWAIT' : ''), $user->ID, $user->cap_key));
    } catch (\NotePress\Snapshot\Failure $failure) {
        if ($nowait && $wpdb->dbh->errno === 3572) {
            throw new Failure('permission_authority_busy', 409);
        }
        throw $failure;
    }
    if (!$actor || count($definition) !== 1 || count($capabilities) !== 1 ||
        $capabilities[0]['meta_key'] !== $user->cap_key ||
        strlen($definition[0]['option_value']) > 262144 || strlen($capabilities[0]['meta_value']) > 65536) {
        throw new Failure('permission_authority_unavailable', 409);
    }
    $snapshot = ['actor' => $user->ID, 'site' => $site, 'cap_key' => $user->cap_key,
        'definition' => $definition[0], 'capabilities' => $capabilities[0]];
    $definitions = maybe_unserialize($definition[0]['option_value']);
    $caps = maybe_unserialize($capabilities[0]['meta_value']);
    if (($expected !== null && $snapshot !== $expected) ||
        !is_array($definitions) || count($definitions) > 128 || !is_array($caps) ||
        $definitions !== $roles->roles || $caps !== $user->caps) {
        throw new Failure('permission_authority_changed', 409);
    }
    foreach ($definitions as $name => $definition) {
        $role = $roles->get_role($name);
        if (!is_array($definition) || !is_array($definition['capabilities'] ?? null) ||
            !$role || get_class($role) !== 'WP_Role' || $role->capabilities !== $definition['capabilities']) {
            throw new Failure('permission_authority_changed', 409);
        }
    }
    $fresh = clone $user;
    $fresh->get_role_caps();
    if (array_diff($fresh->roles, array_keys($definitions)) ||
        $fresh->roles !== $user->roles || $fresh->allcaps !== $user->allcaps) {
        throw new Failure('permission_authority_changed', 409);
    }
    return $snapshot;
}

function authorize($site, $post) {
    if (!is_string($site) || $site !== \NotePress\site_binding()['id'] || !get_current_user_id() ||
        !$post || $post['post_type'] !== 'post' || !in_array($post['post_status'], ['draft', 'publish'], true) ||
        $post['post_password'] !== '' || (int) $post['post_author'] !== get_current_user_id()) {
        throw new Failure('binding_forbidden', 403);
    }
    clean_post_cache((int) $post['ID']);
    if (!\NotePress\Guards\can_edit_post((int) $post['ID'])) {
        throw new Failure('binding_forbidden', 403);
    }
}

function baseline($site, $post) {
    ksort($post, SORT_STRING);
    return 'np-internal-row-v1:sha256:' . hash('sha256', encode(['scope' => 'internal-native-row-only', 'site' => $site, 'row' => $post]));
}

function snapshot($value) {
    $keys = is_array($value) ? array_keys($value) : [];
    sort($keys, SORT_STRING);
    if ($keys !== ['excerpt', 'markdown', 'media', 'terms', 'title'] || $value['media'] !== [] || $value['terms'] !== []) {
        throw new Failure('unsupported_snapshot', 422);
    }
    $normalized = [];
    $bytes = 0;
    foreach (['markdown', 'title', 'excerpt'] as $key) {
        if (!is_string($value[$key]) || preg_match('//u', $value[$key]) !== 1 || str_contains($value[$key], "\0")) {
            throw new Failure('invalid_text', 422);
        }
        $bytes += strlen($value[$key]);
        $normalized[$key] = str_replace(["\r\n", "\r"], "\n", $value[$key]);
    }
    if ($bytes > 262144) {
        throw new Failure('text_limit', 413);
    }
    return $normalized + ['media' => [], 'terms' => []];
}

function work($post_id, $owner) {
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT ID,post_parent,post_status,post_author FROM {$wpdb->posts} WHERE post_type='notepress_work' AND post_parent=%d ORDER BY ID LIMIT 2", $post_id
    ), ARRAY_A);
    if ($wpdb->last_error !== '') {
        throw new Failure('database_failed', 500);
    }
    if (count($rows) > 1) {
        throw new Failure('duplicate_work', 409);
    }
    if (!$rows) {
        return null;
    }
    $native = $rows[0];
    if ((int) $native['post_parent'] !== $post_id || $native['post_status'] !== 'private' || (int) $native['post_author'] !== $owner) {
        throw new Failure('invalid_work', 409);
    }
    $id = (int) $native['ID'];
    wp_cache_delete($id, 'post_meta');
    $state = get_post_meta($id, '_notepress_internal_work', true);
    if (!is_array($state) || ($state['scope'] ?? null) !== 'internal-text-only-v1' ||
        !is_int($state['revision'] ?? null) || $state['revision'] < 1 || !is_string($state['base'] ?? null) ||
        ($state['snapshot'] ?? null) !== snapshot($state['snapshot'] ?? null)) {
        throw new Failure('invalid_work', 409);
    }
    return ['id' => $id, 'state' => $state];
}

function read_work($site, $post_id) {
    global $wpdb;
    try {
        $post = row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id));
        authorize($site, $post);
        return ['scope' => 'internal-text-only-v1', 'base' => baseline($site, $post), 'work' => work($post_id, (int) $post['post_author'])];
    } catch (\Throwable $failure) {
        return error($failure);
    }
}

function require_operation_request($entry, $request_hash) {
    if (!is_string($entry['request_hash'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $entry['request_hash']) ||
        !is_string($request_hash) || !preg_match('/^[a-f0-9]{64}$/D', $request_hash) ||
        !hash_equals($entry['request_hash'], $request_hash)) {
        throw new Failure('operation_payload_conflict', 409);
    }
}

function operation_result($entry, $site, $post_id, $request_hash) {
    if (!$entry) {
        throw new Failure('pending', 503);
    }
    if ($entry['site_binding'] !== $site || (int) $entry['post_id'] !== $post_id ||
        (int) $entry['actor_id'] !== get_current_user_id()) {
        throw new Failure('operation_binding_conflict', 409);
    }
    require_operation_request($entry, $request_hash);
    if ($entry['state'] !== 'complete') {
        throw new Failure('pending', 503);
    }
    $result = json_decode($entry['result_json'], true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($result) || ($result['scope'] ?? null) !== 'internal-text-only-v1' ||
        ($result['site'] ?? null) !== $site || ($result['actor'] ?? null) !== get_current_user_id() ||
        ($result['post'] ?? null) !== $post_id || !is_int($result['work_id'] ?? null) ||
        $result['work_id'] < 1 || !is_int($result['revision'] ?? null) || $result['revision'] < 1 ||
        !is_string($result['base'] ?? null) || !is_string($result['snapshot_hash'] ?? null) ||
        !preg_match('/^[a-f0-9]{64}$/D', $result['snapshot_hash'])) {
        throw new Failure('pending', 503);
    }
    return $result;
}

function read_operation($site, $post_id, $operation_id, $request_hash = null) {
    global $wpdb;
    try {
        if (!is_string($site) || !preg_match('/^np-home-sha256:[a-f0-9]{64}$/D', $site) ||
            !is_int($post_id) || $post_id < 1 ||
            !is_string($operation_id) || !preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $operation_id) ||
            !is_string($request_hash) || !preg_match('/^[a-f0-9]{64}$/D', $request_hash)) {
            throw new Failure('invalid_request', 422);
        }
        authorize($site, row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id)));
        return operation_result(row($wpdb->prepare('SELECT * FROM ' . table() . ' WHERE actor_id=%d AND operation_id=%s',
            get_current_user_id(), $operation_id)), $site, $post_id, $request_hash);
    } catch (\Throwable $failure) {
        return error($failure);
    }
}

function clear_caches($ids) {
    $success = true;
    foreach (array_unique($ids) as $id) {
        try {
            clean_post_cache($id);
        } catch (\Throwable $failure) {
            $success = false;
        }
        foreach (['posts', 'post_meta'] as $group) {
            try {
                wp_cache_delete($id, $group);
            } catch (\Throwable $failure) {
                $success = false;
            }
        }
    }
    return $success;
}

function save_work($request) {
    global $wpdb;
    $original = $wpdb;
    $previous = $wpdb->suppress_errors(true);
    $scoped = null;
    $transaction = false;
    $commit_attempted = false;
    $cache_attempted = false;
    $cache_ok = true;
    $cache_ids = [];
    $result = null;
    try {
        $keys = is_array($request) ? array_keys($request) : [];
        sort($keys, SORT_STRING);
        if ($keys !== ['action', 'actor', 'base', 'expected_revision', 'operation_id', 'post', 'site', 'snapshot'] ||
            ($request['action'] ?? null) !== 'save-internal-work' ||
            !is_int($request['actor'] ?? null) || $request['actor'] !== get_current_user_id() ||
            !is_string($request['site'] ?? null) || !is_int($request['post'] ?? null) || $request['post'] < 1 ||
            !is_string($request['operation_id'] ?? null) || !preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $request['operation_id']) ||
            !is_int($request['expected_revision'] ?? null) || $request['expected_revision'] < 0 || $request['expected_revision'] === PHP_INT_MAX ||
            !is_string($request['base'] ?? null) || !preg_match('/^np-internal-row-v1:sha256:[a-f0-9]{64}$/D', $request['base'])) {
            throw new Failure('invalid_request', 422);
        }
        $request['snapshot'] = snapshot($request['snapshot'] ?? null);
        ksort($request, SORT_STRING);
        $request_hash = hash('sha256', encode($request));
        require_idle_connection();
        if (get_class($original) !== 'wpdb' || is_multisite()) {
            throw new Failure('database_transport_unsupported', 503);
        }
        $scoped = new TransactionDatabase(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $scoped->hide_errors();
        $scoped->suppress_errors(true);
        if (!$scoped->ready || is_wp_error($scoped->set_prefix($original->prefix))) {
            throw new Failure('storage_unavailable', 503);
        }
        $wpdb = $scoped;
        require_innodb();
        sql('START TRANSACTION');
        $transaction = true;
        $table = table();
        sql($wpdb->prepare("INSERT INTO $table (actor_id,operation_id,site_binding,post_id,request_hash,state) VALUES (%d,%s,%s,%d,%s,'pending') ON DUPLICATE KEY UPDATE actor_id=actor_id",
            $request['actor'], $request['operation_id'], $request['site'], $request['post'], $request_hash));
        $entry = row($wpdb->prepare("SELECT * FROM $table WHERE actor_id=%d AND operation_id=%s FOR UPDATE", $request['actor'], $request['operation_id']));
        require_operation_request($entry, $request_hash);
        $post_id = $request['post'];
        $cache_ids[] = $post_id;
        $post = row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE", $post_id));
        $permissions = require_current_permissions();
        authorize($request['site'], $post);
        if ($entry['state'] === 'complete') {
            $result = operation_result($entry, $request['site'], $post_id, $request_hash);
            sql('ROLLBACK');
            $transaction = false;
        } else {
            if (\NotePress\Snapshot\owner($post_id)->managed ||
                row($wpdb->prepare('SELECT post_id FROM ' . \NotePress\PairedWork\tables()['articles'] . ' WHERE post_id=%d', $post_id))) {
                throw new Failure('paired_writer_required', 409);
            }
            $base = baseline($request['site'], $post);
            $existing = work($post_id, $request['actor']);
            if ($base !== $request['base'] || ($existing && $existing['state']['base'] !== $base)) {
                throw new Failure('base_conflict', 409);
            }
            if (($existing ? $existing['state']['revision'] : 0) !== $request['expected_revision']) {
                throw new Failure('revision_conflict', 409);
            }
            $state = ['scope' => 'internal-text-only-v1', 'revision' => $request['expected_revision'] + 1,
                'base' => $base, 'snapshot' => $request['snapshot']];
            $work_id = $existing ? $existing['id'] : wp_insert_post([
                'post_type' => 'notepress_work', 'post_status' => 'private', 'post_parent' => $post_id,
                'post_author' => $request['actor'], 'post_title' => 'NotePress internal work',
            ], true);
            if (is_wp_error($work_id) || !$work_id) {
                throw new Failure('work_write_failed', 500);
            }
            $work_id = (int) $work_id;
            $cache_ids[] = $work_id;
            update_post_meta($work_id, '_notepress_internal_work', wp_slash($state));
            $saved = work($post_id, $request['actor']);
            $native_work = row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $work_id));
            if (!$saved || $saved['id'] !== $work_id || $saved['state'] !== $state ||
                !$native_work || $native_work['post_status'] !== 'private' || (int) $native_work['post_author'] !== $request['actor'] ||
                baseline($request['site'], row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id))) !== $base) {
                throw new Failure('write_readback_failed', 500);
            }
            $result = ['scope' => 'internal-text-only-v1', 'site' => $request['site'], 'actor' => $request['actor'],
                'post' => $post_id, 'work_id' => $work_id, 'revision' => $state['revision'], 'base' => $base,
                'snapshot_hash' => hash('sha256', encode($state['snapshot']))];
            sql($wpdb->prepare("UPDATE $table SET state='complete',result_json=%s WHERE actor_id=%d AND operation_id=%s",
                encode($result), $request['actor'], $request['operation_id']));
            $recorded = row($wpdb->prepare("SELECT * FROM $table WHERE actor_id=%d AND operation_id=%s", $request['actor'], $request['operation_id']));
            if (operation_result($recorded, $request['site'], $post_id, $request_hash) !== $result) {
                throw new Failure('write_readback_failed', 500);
            }
            require_current_permissions($permissions);
            authorize($request['site'], row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id)));
            $commit_attempted = true;
            sql('COMMIT');
            $transaction = false;
            $cache_attempted = true;
            $cache_ok = clear_caches($cache_ids);
            if (!$cache_ok || read_operation($request['site'], $post_id, $request['operation_id'], $request_hash) !== $result ||
                work($post_id, $request['actor']) !== $saved) {
                throw new Failure('pending', 503);
            }
        }
    } catch (\Throwable $failure) {
        if ($transaction) {
            try {
                if (isset($post_id)) {
                    $cache_ids = array_merge($cache_ids, array_map('intval', $wpdb->get_col($wpdb->prepare(
                        "SELECT ID FROM {$wpdb->posts} WHERE post_type='notepress_work' AND post_parent=%d ORDER BY ID LIMIT 2", $post_id
                    ))));
                    if ($wpdb->last_error !== '') {
                        $commit_attempted = true;
                    }
                }
            } catch (\Throwable $cleanup_failure) {
                $commit_attempted = true;
            }
            try {
                if ($wpdb->query('ROLLBACK') === false) {
                    $commit_attempted = true;
                }
            } catch (\Throwable $rollback_failure) {
                $commit_attempted = true;
            }
        }
        $result = $commit_attempted ? new \WP_Error('notepress_internal_pending', 'Outcome requires operation lookup; do not create a replacement.',
            ['status' => 503, 'outcome' => 'unknown']) : error($failure);
    } finally {
        $wpdb = $original;
        $cleanup_ok = $cache_attempted ? $cache_ok : clear_caches($cache_ids);
        try {
            if ($scoped && $scoped->ready && !$scoped->close()) {
                $cleanup_ok = false;
            }
        } catch (\Throwable $close_failure) {
            $cleanup_ok = false;
        }
        $original->suppress_errors($previous);
        if (!$cleanup_ok) {
            if (is_wp_error($result)) {
                $result->add_data(array_merge($result->get_error_data() ?: [], ['cleanup_failed' => true]));
            } else {
                $result = new \WP_Error('notepress_internal_pending', 'Outcome requires operation lookup; cleanup failed.',
                    ['status' => 503, 'outcome' => 'unknown', 'cleanup_failed' => true]);
            }
        }
    }
    return $result;
}
