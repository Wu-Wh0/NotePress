<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('NOTEPRESS_TEST_ONLY') !== '1' || !getenv('WP_ROOT')) {
    throw new RuntimeException('TESTONLY: explicit isolated WordPress CLI environment required');
}
require rtrim(getenv('WP_ROOT'), '/') . '/wp-load.php';
if (DB_NAME !== 'notepress_test' || !in_array(parse_url(home_url('/'), PHP_URL_HOST), ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('TESTONLY: independent loopback test database required');
}
if (!function_exists('NotePress\\site_binding')) {
    require dirname(__DIR__) . '/notepress/notepress.php';
} else {
    if (!function_exists('NotePress\\Storage\\save_work')) {
        require_once dirname(__DIR__) . '/notepress/storage.php';
    } elseif (hash_file('sha256', (new ReflectionFunction('NotePress\\Storage\\save_work'))->getFileName()) !==
        hash_file('sha256', dirname(__DIR__) . '/notepress/storage.php')) {
        throw new RuntimeException('TESTONLY: installed storage differs from test candidate');
    }
}
\NotePress\Storage\register_type();

use function NotePress\Storage\{save_work, read_work, read_operation, install_schema, table};

function verify($condition, $reason) {
    if (!$condition) {
        throw new RuntimeException('TESTONLY assertion: ' . $reason);
    }
}

function rejection($result, $code) {
    verify(is_wp_error($result) && $result->get_error_code() === 'notepress_internal_' . $code, $code);
}

function owned_fixture($id, $run) {
    $post = get_post($id);
    verify($id > 0 && $post && (int) $post->post_author === get_current_user_id() &&
        get_post_meta($id, '_notepress_test_run', true) === $run, 'owned_fixture');
}

function expected_request_hash($request) {
    $normalized = $request;
    $normalized['snapshot'] = [];
    foreach (['markdown', 'title', 'excerpt'] as $key) {
        $normalized['snapshot'][$key] = str_replace(["\r\n", "\r"], "\n", $request['snapshot'][$key]);
    }
    $normalized['snapshot'] += ['media' => $request['snapshot']['media'], 'terms' => $request['snapshot']['terms']];
    ksort($normalized, SORT_STRING);
    return hash('sha256', \NotePress\Storage\encode($normalized));
}

$mode = $argv[1] ?? 'main';
if ($mode === 'worker') {
    $job = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
    wp_set_current_user($job['actor']);
    owned_fixture($job['post'], $job['run']);
    $hold = static function ($data) use ($job) {
        if (($data['post_type'] ?? '') === 'notepress_work' && (int) ($data['post_parent'] ?? 0) === $job['post']) {
            echo "READY\n";
            flush();
            usleep(600000);
        }
        return $data;
    };
    if ($job['hold']) {
        add_filter('wp_insert_post_data', $hold);
    }
    $started = microtime(true);
    $result = save_work($job['request']);
    echo wp_json_encode(['started' => $started, 'finished' => microtime(true),
        'result' => is_wp_error($result) ? ['error' => $result->get_error_code()] : $result]) . "\n";
    exit;
}

global $wpdb;
$run = 'np-storage-' . bin2hex(random_bytes(5));
$checks = [];
$accounts = [];
foreach (['author', 'other'] as $suffix) {
    $id = wp_insert_user(['user_login' => $run . '-' . $suffix, 'user_pass' => bin2hex(random_bytes(24)), 'role' => 'author']);
    verify(!is_wp_error($id), 'synthetic_author_created');
    $accounts[$suffix] = (int) $id;
}
wp_set_current_user($accounts['author']);
$posts = [];
foreach (['primary', 'concurrent', 'duplicate', 'failed-create'] as $name) {
    $id = wp_insert_post(['post_type' => 'post', 'post_status' => 'draft', 'post_author' => get_current_user_id(),
        'post_title' => 'TESTONLY ' . $run . ' ' . $name, 'post_content' => 'TESTONLY untouched public content'], true);
    verify(!is_wp_error($id) && $id > 0 && (int) get_post($id)->post_author === get_current_user_id(), 'synthetic_post_created');
    update_post_meta($id, '_notepress_test_run', $run);
    $posts[$name] = (int) $id;
}
$post_id = $posts['primary'];
owned_fixture($post_id, $run);
$public_before = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id), ARRAY_A);
$terms_before = wp_get_object_terms($post_id, ['category', 'post_tag'], ['fields' => 'ids']);
verify(install_schema() === true, 'schema_install');
$type = get_post_type_object('notepress_work');
verify(!$type->public && !$type->show_ui && !$type->show_in_rest && !$type->can_export, 'private_cpt');
$context = read_work(\NotePress\site_binding()['id'], $post_id);
verify(!is_wp_error($context) && $context['work'] === null, 'empty_work');
$request = ['action' => 'save-internal-work', 'actor' => get_current_user_id(), 'site' => \NotePress\site_binding()['id'],
    'post' => $post_id, 'operation_id' => $run . '-create', 'expected_revision' => 0, 'base' => $context['base'],
    'snapshot' => ['markdown' => "TESTONLY **raw**\r\n<script>literal</script> $\\frac{a}{b}$", 'title' => "标题\r\n原文",
        'excerpt' => '', 'media' => [], 'terms' => []]];
$created = save_work($request);
verify(!is_wp_error($created) && $created['revision'] === 1 && $created['work_id'] > 0, 'create_revision_one');
$work_id = $created['work_id'];
$state = read_work($request['site'], $post_id)['work']['state'];
verify($state['snapshot']['markdown'] === str_replace("\r\n", "\n", $request['snapshot']['markdown']) &&
    $state['snapshot']['title'] === "标题\n原文" && $state['snapshot']['excerpt'] === '', 'exact_raw_source_and_lf');
verify($state['snapshot']['media'] === [] && $state['snapshot']['terms'] === [], 'empty_references');
$updated_request = $request;
$updated_request['operation_id'] = $run . '-update';
$updated_request['expected_revision'] = 1;
$updated_request['snapshot']['markdown'] = '';
$updated = save_work($updated_request);
verify(!is_wp_error($updated) && $updated['work_id'] === $work_id && $updated['revision'] === 2 &&
    read_work($request['site'], $post_id)['work']['state']['snapshot']['markdown'] === '', 'update_same_id_empty_source');
verify(save_work($request) === $created &&
    read_operation($request['site'], $post_id, $request['operation_id'], expected_request_hash($request)) === $created,
    'replay_original_result_after_later_revision');
$checks['create_update_raw_lf_and_original_operation_replay'] = true;
$lookup_state = static function () use ($wpdb, $post_id, $work_id, $accounts) {
    return [
        'posts' => $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID IN (%d,%d) ORDER BY ID", $post_id, $work_id), ARRAY_A),
        'meta' => $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->postmeta} WHERE post_id IN (%d,%d) ORDER BY meta_id", $post_id, $work_id), ARRAY_A),
        'operations' => $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . table() . ' WHERE actor_id=%d ORDER BY operation_id', $accounts['author']), ARRAY_A),
    ];
};
$lookup = static function ($arguments) use ($lookup_state) {
    $before = $lookup_state();
    $result = read_operation(...$arguments);
    verify($lookup_state() === $before, 'recovery_lookup_preserves_result_rows_and_work');
    return $result;
};
$request_hash = expected_request_hash($request);
verify($lookup([$request['site'], $post_id, $request['operation_id'], $request_hash]) === $created,
    'matching_request_digest_recovers_original_revision_after_later_work');
rejection($lookup([$request['site'], $post_id, $request['operation_id'], hash('sha256', 'TESTONLY another request')]),
    'operation_payload_conflict');
foreach ([null, '', [], false, str_repeat('a', 63), str_repeat('a', 65), str_repeat('A', 64), $request_hash . "\n",
    'np-public-v1:sha256:' . $request_hash] as $invalid_hash) {
    rejection($lookup([$request['site'], $post_id, $request['operation_id'], $invalid_hash]), 'invalid_request');
}
rejection($lookup([$request['site'], $post_id, $request['operation_id']]), 'invalid_request');
$checks['recovery_requires_canonical_expected_request_digest_and_retains_original_result'] = true;
foreach ([
    [null, $post_id, $request['operation_id'], $request_hash],
    [[], $post_id, $request['operation_id'], $request_hash],
    ['', $post_id, $request['operation_id'], $request_hash],
    [$request['site'], (string) $post_id, $request['operation_id'], $request_hash],
    [$request['site'], 0, $request['operation_id'], $request_hash],
    [$request['site'], [], $request['operation_id'], $request_hash],
] as $invalid_lookup) {
    rejection($lookup($invalid_lookup), 'invalid_request');
}
foreach ([null, [], '', 1, str_repeat('a', 65), $request['operation_id'] . "\n", 'has space', '操作'] as $invalid_id) {
    rejection($lookup([$request['site'], $post_id, $invalid_id, $request_hash]), 'invalid_request');
}
$checks['recovery_site_post_and_operation_identifiers_are_strictly_validated'] = true;
$lookup_sql = $wpdb->prepare('SELECT * FROM ' . table() . ' WHERE actor_id=%d AND operation_id=%s',
    $request['actor'], $request['operation_id']);
foreach (['NULL', "'INVALID'"] as $invalid_stored_hash) {
    $projected = 0;
    $invalid_hash_filter = static function ($query) use ($lookup_sql, $invalid_stored_hash, &$projected) {
        if ($query === $lookup_sql) {
            $projected++;
            return str_replace('SELECT * FROM ', 'SELECT actor_id,operation_id,site_binding,post_id,' .
                $invalid_stored_hash . ' AS request_hash,state,result_json FROM ', $query);
        }
        return $query;
    };
    add_filter('query', $invalid_hash_filter);
    try {
        rejection($lookup([$request['site'], $post_id, $request['operation_id'], $request_hash]), 'operation_payload_conflict');
        verify($projected === 1, 'invalid_stored_digest_projected_only_for_lookup');
    } finally {
        remove_filter('query', $invalid_hash_filter);
    }
}
$pending_request = $updated_request;
$pending_request['operation_id'] = $run . '-pending-lookup';
verify($wpdb->insert(table(), [
    'actor_id' => $request['actor'], 'operation_id' => $pending_request['operation_id'],
    'site_binding' => $request['site'], 'post_id' => $post_id, 'request_hash' => expected_request_hash($pending_request),
    'state' => 'pending', 'result_json' => null,
]) === 1, 'new_testonly_unresolved_operation_fixture');
rejection($lookup([$request['site'], $post_id, $pending_request['operation_id'], expected_request_hash($pending_request)]), 'pending');
rejection($lookup([$request['site'], $post_id, str_repeat('a', 64), $request_hash]), 'pending');
$checks['invalid_stored_digest_and_missing_or_pending_results_do_not_authorize_retry'] = true;
foreach ([['post_status' => 'draft'], ['post_author' => $accounts['other']]] as $invalid_row) {
    verify($wpdb->update($wpdb->posts, $invalid_row, ['ID' => $work_id]) !== false, 'change_owned_work_fixture');
    rejection(read_work($request['site'], $post_id), 'invalid_work');
    verify($wpdb->update($wpdb->posts, ['post_status' => 'private', 'post_author' => $accounts['author']], ['ID' => $work_id]) !== false, 'restore_owned_work_fixture');
    clean_post_cache($work_id);
}
$checks['invalid_work_status_or_owner_not_readable'] = true;
$conflict = $updated_request;
$conflict['operation_id'] = $run . '-stale';
rejection(save_work($conflict), 'revision_conflict');
$conflict = $request;
$conflict['snapshot']['title'] = 'changed payload';
rejection(save_work($conflict), 'operation_payload_conflict');
$checks['stale_revision_and_changed_payload_rejected'] = true;
$wrong_object = $request;
$wrong_object['post'] = $posts['concurrent'];
rejection(save_work($wrong_object), 'operation_payload_conflict');
rejection(read_operation($request['site'], $posts['concurrent'], $request['operation_id'], expected_request_hash($request)), 'operation_binding_conflict');
$checks['operation_cannot_change_object'] = true;
foreach (['media' => [123], 'terms' => [1], 'markdown' => "\xff"] as $field => $value) {
    $invalid = $updated_request;
    $invalid['snapshot'][$field] = $value;
    rejection(save_work($invalid), $field === 'markdown' ? 'invalid_text' : 'unsupported_snapshot');
}
$limit = $updated_request;
$limit['snapshot'] = ['markdown' => str_repeat('x', 262145), 'title' => '', 'excerpt' => '', 'media' => [], 'terms' => []];
rejection(save_work($limit), 'text_limit');
$limit['operation_id'] = $run . '-boundary';
$limit['expected_revision'] = 2;
$limit['snapshot']['markdown'] = str_repeat('x', 262144);
$boundary = save_work($limit);
verify(!is_wp_error($boundary) && $boundary['revision'] === 3, 'exact_text_boundary');
$checks['unsupported_references_utf8_and_text_boundaries'] = true;
verify(\NotePress\Storage\connection_in_transaction() === false, 'idle_connection');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    verify(\NotePress\Storage\connection_in_transaction() === false, 'idle_connection_with_strict_mysqli');
} finally {
    mysqli_report(MYSQLI_REPORT_OFF);
}
$caller_connection_id = $wpdb->dbh->thread_id;
foreach (['START TRANSACTION', 'START TRANSACTION READ ONLY', 'SET autocommit=0'] as $begin) {
    verify($wpdb->query($begin) !== false, 'open_outer_context_' . $begin);
    rejection(save_work($limit), 'transaction_context_unsupported');
    verify($wpdb->dbh->thread_id === $caller_connection_id, 'same_caller_connection_' . $begin);
    verify($wpdb->query('ROLLBACK') !== false, 'rollback_outer_context_' . $begin);
}
verify($wpdb->query('SET autocommit=1') !== false, 'restore_autocommit');
$marker_sql = $wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $run . '-rollback-marker');
verify($wpdb->query('START TRANSACTION') !== false, 'open_outer_write');
verify($wpdb->insert($wpdb->options, [
    'option_name' => $run . '-rollback-marker', 'option_value' => 'before', 'autoload' => 'off',
]) === 1, 'insert_outer_marker');
verify($wpdb->query('SAVEPOINT testonly_outer_marker') !== false, 'create_outer_savepoint');
verify($wpdb->update($wpdb->options, ['option_value' => 'after'], ['option_name' => $run . '-rollback-marker']) === 1,
    'update_outer_marker');
$query_filter = static fn($query) => str_starts_with($query, 'SELECT @@session.') ? 'SELECT 1, 0' : $query;
add_filter('query', $query_filter);
try {
    rejection(save_work($limit), 'transaction_context_unsupported');
} finally {
    remove_filter('query', $query_filter);
}
verify($wpdb->dbh->thread_id === $caller_connection_id && $wpdb->get_var($marker_sql) === 'after',
    'same_outer_connection_and_dml');
verify($wpdb->query('ROLLBACK TO SAVEPOINT testonly_outer_marker') !== false &&
    $wpdb->get_var($marker_sql) === 'before', 'outer_savepoint_untouched');
verify($wpdb->query('ROLLBACK') !== false && $wpdb->get_var($marker_sql) === null, 'outer_dml_rolled_back');
$checks['outer_transactions_and_autocommit_off_refused_with_savepoint_and_dml_preserved'] = true;

$xid = $wpdb->prepare('%s', $run . '-xa');
verify($wpdb->query("XA START $xid") !== false, 'open_outer_xa');
verify($wpdb->insert($wpdb->options, [
    'option_name' => $run . '-rollback-marker', 'option_value' => 'xa', 'autoload' => 'off',
]) === 1, 'insert_xa_marker');
rejection(save_work($limit), 'transaction_context_unsupported');
verify($wpdb->query("XA END $xid") !== false, 'end_outer_xa');
$xa_refusal = save_work($limit);
verify(is_wp_error($xa_refusal) && in_array($xa_refusal->get_error_code(),
    ['notepress_internal_transaction_context_unsupported', 'notepress_internal_database_failed'], true), 'reject_ended_xa');
verify($wpdb->query("XA ROLLBACK $xid") !== false && $wpdb->get_var($marker_sql) === null, 'outer_xa_rolled_back');
$checks['outer_xa_refused_and_rolled_back'] = true;

$caller = $wpdb;
$disconnected = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
verify($disconnected->ready, 'disconnect_fixture_ready');
$connection = $disconnected->dbh;
$disconnected_id = $connection->thread_id;
verify($caller->query('KILL CONNECTION ' . $disconnected_id) !== false, 'disconnect_fixture_handle');
$wpdb = $disconnected;
try {
    foreach ([MYSQLI_REPORT_OFF, MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT] as $mode) {
        mysqli_report($mode);
        rejection(save_work($limit), 'database_failed');
        verify($wpdb->dbh === $connection, 'failed_probe_did_not_replace_handle');
    }
} finally {
    mysqli_report(MYSQLI_REPORT_OFF);
    $wpdb = $caller;
}
verify(\NotePress\Storage\connection_in_transaction() === false, 'caller_idle_after_probe_failure');
$checks['lost_connection_refused_without_reconnect'] = true;

$scoped = new \NotePress\Storage\TransactionDatabase(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
verify($scoped->ready && !is_wp_error($scoped->set_prefix($caller->prefix)) &&
    $scoped->dbh->thread_id !== $caller_connection_id, 'independent_permission_connection');
$wpdb = $scoped;
try {
    foreach ([
        'permission_context_unsupported' => static fn() => \NotePress\Storage\require_current_permissions(),
        'preview_transaction_required' => static fn() => \NotePress\Preview\consume_publication([], [], ''),
    ] as $reason => $check) {
        $refused = false;
        try {
            $check();
        } catch (\NotePress\Storage\Failure $failure) {
            $refused = $failure->getMessage() === $reason;
        }
        verify($refused, $reason);
    }
    verify($scoped->query('START TRANSACTION') !== false, 'open_permission_transaction');
    $authority = \NotePress\Storage\require_current_permissions();
    $locked = [
        $caller->prepare("SELECT option_id FROM {$caller->options} WHERE option_id=%d", $authority['definition']['option_id']),
        $caller->prepare("SELECT ID FROM {$caller->users} WHERE ID=%d", $authority['actor']),
        $caller->prepare("SELECT umeta_id FROM {$caller->usermeta} WHERE umeta_id=%d", $authority['capabilities']['umeta_id']),
    ];
    verify($caller->query('START TRANSACTION') !== false, 'open_competing_permission_transaction');
    foreach ($locked as $query) {
        verify($caller->dbh->query($query . ' FOR UPDATE NOWAIT') === false &&
            in_array($caller->dbh->errno, [1205, 3572], true), 'authority_row_locked_on_independent_connection');
    }
    verify($scoped->query('ROLLBACK') !== false, 'release_authority_locks');
    foreach ($locked as $query) {
        verify($caller->dbh->query($query . ' FOR UPDATE NOWAIT') instanceof mysqli_result, 'authority_row_unlocked');
    }
    verify($caller->query('ROLLBACK') !== false, 'finish_competing_permission_transaction');
    verify($scoped->query('SET autocommit=0') !== false && $scoped->query('START TRANSACTION') !== false,
        'open_scoped_transaction_with_autocommit_off');
    $probe = \NotePress\Storage\connection_in_transaction();
    verify($probe === (str_contains($scoped->dbh->server_info, '-MariaDB') ? true : null),
        'native_mariadb_positive_status_and_conservative_mysql_status_with_autocommit_off');
} finally {
    $scoped->query('ROLLBACK');
    $scoped->close();
    $wpdb = $caller;
    $caller->query('ROLLBACK');
}
$checks['permission_and_ticket_require_live_transaction_and_authority_rows_are_locked'] = true;
$operations_table = table();
$nontransactional_table = $wpdb->prefix . 'testonly_' . str_replace('-', '_', $run) . '_operations';
verify($wpdb->query("CREATE TABLE $nontransactional_table (id INT) ENGINE=MyISAM COMMENT='TESTONLY $run'") !== false, 'owned_nontransactional_table');
$engine_filter = static function ($query) use ($operations_table, $nontransactional_table) {
    return str_contains($query, 'information_schema.TABLES') && str_contains($query, 'TABLE_NAME IN') ?
        str_replace("'" . $operations_table . "'", "'" . $nontransactional_table . "'", $query) : $query;
};
add_filter('query', $engine_filter);
rejection(save_work($limit), 'storage_unavailable');
remove_filter('query', $engine_filter);
$checks['non_innodb_storage_rejected'] = true;
wp_set_current_user($accounts['other']);
$foreign = $request;
$foreign['actor'] = get_current_user_id();
rejection(save_work($foreign), 'binding_forbidden');
rejection(read_operation($request['site'], $post_id, $request['operation_id'], expected_request_hash($request)), 'binding_forbidden');
wp_set_current_user($accounts['author']);
$wrong_site = $request;
$wrong_site['site'] = 'np-home-sha256:' . str_repeat('0', 64);
$wrong_site['operation_id'] = $run . '-wrong-site';
rejection(save_work($wrong_site), 'binding_forbidden');
rejection(read_operation($wrong_site['site'], $post_id, $request['operation_id'], expected_request_hash($request)), 'binding_forbidden');
$checks['actor_site_and_operation_lookup_binding'] = true;
$fault = $limit;
$fault['operation_id'] = $run . '-rollback';
$fault['expected_revision'] = 3;
$fault['snapshot']['markdown'] = 'TESTONLY must roll back';
$before_fault = read_work($request['site'], $post_id);
$filter = static function ($check, $object_id, $key) use ($work_id) {
    return $object_id === $work_id && $key === '_notepress_internal_work' ? true : $check;
};
add_filter('update_post_metadata', $filter, 10, 3);
rejection(save_work($fault), 'write_readback_failed');
remove_filter('update_post_metadata', $filter, 10);
verify(read_work($request['site'], $post_id) === $before_fault, 'rollback_exact_work');
verify((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . table() . ' WHERE actor_id=%d AND operation_id=%s',
    $request['actor'], $fault['operation_id'])) === 0, 'rollback_operation_absent');
$checks['filtered_write_rolls_back_work_and_operation'] = true;
$failed_create = $request;
$failed_create['post'] = $posts['failed-create'];
$failed_create['base'] = read_work($request['site'], $failed_create['post'])['base'];
$failed_create['operation_id'] = $run . '-failed-create';
$create_filter = static function ($data) {
    if (($data['post_type'] ?? '') === 'notepress_work') {
        $data['post_status'] = 'draft';
    }
    return $data;
};
add_filter('wp_insert_post_data', $create_filter);
rejection(save_work($failed_create), 'invalid_work');
remove_filter('wp_insert_post_data', $create_filter);
verify(read_work($request['site'], $failed_create['post'])['work'] === null &&
    (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . table() . ' WHERE actor_id=%d AND operation_id=%s',
        $request['actor'], $failed_create['operation_id'])) === 0, 'failed_creation_leaves_no_work_or_operation');
$checks['failed_creation_rolls_back_without_replacement'] = true;
$hook_failure = $failed_create;
$hook_failure['operation_id'] = $run . '-hook-failure';
$hook_work_id = 0;
$throwing_hook = static function ($id, $post) use (&$hook_work_id, $failed_create) {
    if ((int) $post->post_parent === $failed_create['post']) {
        $hook_work_id = $id;
        get_post($id);
        throw new RuntimeException('TESTONLY private hook failure text');
    }
};
add_action('save_post_notepress_work', $throwing_hook, 10, 2);
rejection(save_work($hook_failure), 'unexpected_failure');
remove_action('save_post_notepress_work', $throwing_hook, 10);
verify($hook_work_id > 0 && wp_cache_get($hook_work_id, 'posts') === false && get_post($hook_work_id) === null &&
    read_work($request['site'], $hook_failure['post'])['work'] === null, 'throwing_hook_rollback_clears_unreturned_work_id');
$checks['throwing_insert_hook_rolls_back_and_clears_unreturned_id_cache'] = true;
$disconnect = $failed_create;
$disconnect['operation_id'] = $run . '-disconnect';
$original_database = $wpdb;
$original_connection = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
$killed_connection = 0;
$disconnect_filter = static function ($query) use ($original_database, $original_connection, &$killed_connection) {
    global $wpdb;
    if (!$killed_connection && str_starts_with(str_replace('`', '', $query), "INSERT INTO {$original_database->posts} ") && str_contains($query, "'notepress_work'")) {
        verify($wpdb instanceof \NotePress\Storage\TransactionDatabase, 'kill_only_scoped_database');
        $killed_connection = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
        verify($killed_connection > 0 && $killed_connection !== $original_connection, 'kill_only_new_connection');
        verify($original_database->query('KILL CONNECTION ' . $killed_connection) !== false, 'kill_owned_scoped_connection');
    }
    return $query;
};
add_filter('query', $disconnect_filter);
rejection(save_work($disconnect), 'pending');
remove_filter('query', $disconnect_filter);
verify($killed_connection > 0 && $wpdb === $original_database &&
    (int) $wpdb->get_var('SELECT CONNECTION_ID()') === $original_connection &&
    read_work($request['site'], $disconnect['post'])['work'] === null &&
    (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . table() . ' WHERE actor_id=%d AND operation_id=%s',
        $request['actor'], $disconnect['operation_id'])) === 0, 'disconnect_does_not_retry_dml_outside_transaction');
$checks['killed_scoped_connection_does_not_reconnect_or_autocommit_dml'] = true;
$unknown = $fault;
$unknown['operation_id'] = $run . '-unknown';
$after_commit = false;
$query_filter = static function ($query) use (&$after_commit) {
    if ($query === 'COMMIT') {
        $after_commit = true;
    } elseif ($after_commit && str_starts_with($query, 'SELECT * FROM ') && str_contains($query, 'notepress_operations')) {
        throw new RuntimeException('TESTONLY lost readback');
    }
    return $query;
};
add_filter('query', $query_filter);
rejection(save_work($unknown), 'pending');
remove_filter('query', $query_filter);
$recovered = read_operation($request['site'], $post_id, $unknown['operation_id'], expected_request_hash($unknown));
verify(!is_wp_error($recovered) && $recovered['work_id'] === $work_id && $recovered['revision'] === 4 &&
    save_work($unknown) === $recovered, 'unknown_recovered_same_id_no_recreate');
$checks['post_commit_read_failure_requires_lookup_without_recreation'] = true;
$commit_fault = $unknown;
$commit_fault['operation_id'] = $run . '-commit-failure';
$commit_fault['expected_revision'] = 4;
$commit_filter = static function ($query) {
    return $query === 'COMMIT' ? 'TESTONLY deliberate invalid commit statement' : $query;
};
add_filter('query', $commit_filter);
rejection(save_work($commit_fault), 'pending');
remove_filter('query', $commit_filter);
verify(read_work($request['site'], $post_id)['work']['state']['revision'] === 4 &&
    (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='notepress_work' AND post_parent=%d", $post_id)) === 1,
    'failed_commit_no_replacement');
$checks['commit_error_is_unknown_without_replacement'] = true;
$cleanup_fault = $unknown;
$cleanup_fault['operation_id'] = $run . '-cleanup';
$cleanup_fault['expected_revision'] = 4;
$after_commit = false;
$mark_commit = static function ($query) use (&$after_commit) {
    if ($query === 'COMMIT') {
        $after_commit = true;
    }
    return $query;
};
$cache_hook = static function () use (&$after_commit) {
    if ($after_commit) {
        throw new RuntimeException('TESTONLY cleanup hook failed');
    }
};
add_filter('query', $mark_commit);
add_action('clean_post_cache', $cache_hook);
$cleanup_result = save_work($cleanup_fault);
rejection($cleanup_result, 'pending');
verify($cleanup_result->get_error_data()['cleanup_failed'] === true, 'cleanup_failure_recorded');
remove_action('clean_post_cache', $cache_hook);
remove_filter('query', $mark_commit);
$cleanup_recovered = read_operation($request['site'], $post_id, $cleanup_fault['operation_id'], expected_request_hash($cleanup_fault));
verify($wpdb === $original_database && !is_wp_error($cleanup_recovered) && $cleanup_recovered['revision'] === 5, 'cleanup_failure_preserves_lookup_and_original_connection');
$checks['cache_hook_failure_preserves_pending_and_restores_original_database'] = true;
verify($wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id), ARRAY_A) === $public_before &&
    wp_get_object_terms($post_id, ['category', 'post_tag'], ['fields' => 'ids']) === $terms_before &&
    !get_post_meta($post_id, '_notepress_managed', true), 'public_fields_terms_and_management_untouched');
$checks['public_native_fields_terms_and_management_untouched'] = true;
owned_fixture($post_id, $run);
wp_update_post(['ID' => $post_id, 'post_title' => 'TESTONLY changed native baseline ' . $run]);
$changed_base = read_work($request['site'], $post_id)['base'];
$old_base = $unknown;
$old_base['operation_id'] = $run . '-base';
$old_base['expected_revision'] = 5;
rejection(save_work($old_base), 'base_conflict');
$old_base['base'] = $changed_base;
rejection(save_work($old_base), 'base_conflict');
$checks['current_and_original_work_base_must_both_match'] = true;
$duplicate_post = $posts['duplicate'];
$duplicate = $request;
$duplicate['post'] = $duplicate_post;
$duplicate['base'] = read_work($request['site'], $duplicate_post)['base'];
$duplicate['operation_id'] = $run . '-duplicate';
foreach ([1, 2] as $index) {
    wp_insert_post(['post_type' => 'notepress_work', 'post_status' => 'private', 'post_parent' => $duplicate_post,
        'post_author' => $request['actor'], 'post_title' => 'TESTONLY duplicate ' . $run], true);
}
rejection(save_work($duplicate), 'duplicate_work');
$checks['duplicate_work_fails_closed'] = true;
$parallel = $request;
$parallel['post'] = $posts['concurrent'];
$parallel['operation_id'] = $run . '-parallel';
$parallel['base'] = read_work($request['site'], $parallel['post'])['base'];
$children = [];
foreach ([true, false] as $hold) {
    $pipes = [];
    $process = proc_open([PHP_BINARY, __FILE__, 'worker'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    verify(is_resource($process), 'parallel_process');
    $parallel_request = $parallel;
    $parallel_request['operation_id'] .= $hold ? '-first' : '-second';
    fwrite($pipes[0], wp_json_encode(['run' => $run, 'post' => $parallel['post'], 'actor' => $request['actor'], 'hold' => $hold, 'request' => $parallel_request]));
    fclose($pipes[0]);
    stream_set_timeout($pipes[1], 15);
    if ($hold) {
        verify(trim(fgets($pipes[1])) === 'READY', 'parallel_barrier');
    }
    $children[] = [$process, $pipes];
}
$results = [];
foreach ($children as [$process, $pipes]) {
    $output = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    verify(proc_close($process) === 0 && $stderr === '', 'parallel_clean_exit');
    $results[] = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
}
verify($results[1]['started'] < $results[0]['finished'] && $results[0]['started'] < $results[1]['finished'], 'parallel_execution_overlap');
verify(!isset($results[0]['result']['error']) && ($results[1]['result']['error'] ?? null) === 'notepress_internal_revision_conflict' && $results[0]['result']['revision'] === 1 &&
    (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='notepress_work' AND post_parent=%d", $parallel['post'])) === 1,
    'parallel_parent_lock_single_work');
$checks['concurrent_parent_lock_one_work_and_stale_revision_rejection'] = true;
echo wp_json_encode(['TESTONLY' => true, 'status' => 'passed', 'run' => $run, 'wordpress' => $wp_version, 'php' => PHP_VERSION,
    'accounts' => $accounts, 'posts' => $posts, 'work_id' => $work_id, 'nontransactional_test_table' => $nontransactional_table, 'checks' => $checks,
    'limits' => 'Internal text-only storage on an isolated test site. No adopt/work/operations routes, renderer, complete fingerprint, native writer protection, real HTTP, external cache/hook rollback or publication. New synthetic fixtures retained; P0 objects untouched.']) . "\n";
