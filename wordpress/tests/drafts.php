<?php
declare(strict_types=1);

namespace NotePress\Tests\Drafts;

use function NotePress\Drafts\{create, request_hash, read_operation};

if (PHP_SAPI !== 'cli' || getenv('NOTEPRESS_TEST_ONLY') !== '1' || !getenv('WP_ROOT')) {
    throw new \RuntimeException('TESTONLY isolated WordPress CLI required');
}
require rtrim(getenv('WP_ROOT'), '/') . '/wp-load.php';
if (DB_NAME !== 'notepress_test' || home_url('/') !== 'http://127.0.0.1:18086/' ||
    !function_exists('NotePress\\Drafts\\create') ||
    hash_file('sha256', (new \ReflectionFunction('NotePress\\Drafts\\create'))->getFileName()) !==
        hash_file('sha256', dirname(__DIR__) . '/notepress/drafts.php')) {
    throw new \RuntimeException('TESTONLY installed draft candidate required');
}

function verify($condition, $reason) {
    if (!$condition) {
        throw new \RuntimeException('TESTONLY assertion: ' . $reason);
    }
}

function refused($value, $reason, $status = 409) {
    verify(is_wp_error($value) && $value->get_error_code() === 'notepress_internal_' . $reason &&
        $value->get_error_data()['status'] === $status, 'typed_' . $reason);
}

if (($argv[1] ?? '') === 'worker') {
    $job = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
    wp_set_current_user($job['request']['actor']);
    verify(wp_get_current_user()->user_login === $job['run'] . '-creator', 'own_worker');
    if ($job['hold']) {
        $held = false;
        $hold = static function ($query) use (&$held) {
            global $wpdb;
            if (!$held && str_starts_with($query, "INSERT INTO `{$wpdb->posts}`")) {
                $held = true;
                echo "READY\n";
                flush();
                usleep(800000);
            }
            return $query;
        };
        add_filter('query', $hold);
    }
    $started = microtime(true);
    $result = create($job['request']);
    verify(!is_wp_error($result), 'worker_created');
    echo wp_json_encode(['started' => $started, 'finished' => microtime(true), 'result' => $result]) . "\n";
    exit;
}

global $wpdb, $wp_object_cache;
$run = 'np-draft-' . bin2hex(random_bytes(5));
$creator = wp_insert_user(['user_login' => $run . '-creator',
    'user_pass' => wp_generate_password(48, true, true), 'role' => 'contributor']);
$other = wp_insert_user(['user_login' => $run . '-other',
    'user_pass' => wp_generate_password(48, true, true), 'role' => 'contributor']);
verify(is_int($creator) && is_int($other), 'fresh_actors');
wp_set_current_user($creator);
verify(current_user_can('edit_posts') && !current_user_can('publish_posts'), 'creator_cannot_publish');
$site = \NotePress\site_binding()['id'];
$operations = \NotePress\Storage\table();
$checks = [];
$requests = [];
$created = [];
$request = static function ($label) use ($run, $site, $creator) {
    return ['schema' => 'np-draft-request-v1', 'action' => 'create-draft', 'site' => $site,
        'actor' => $creator, 'post' => 0, 'operation_id' => $run . '-' . $label,
        'title' => "TESTONLY 中文草稿 🙂 '引号' " . $label];
};
$own_posts = static function () use ($wpdb, $creator) {
    return $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$wpdb->posts} WHERE post_author=%d ORDER BY ID", $creator), ARRAY_A);
};
$lookup = static function ($value) use ($site) {
    return read_operation($site, $value['operation_id'], request_hash($value));
};

$first = $request('first');
$requests['first'] = $first;
$result = create($first);
verify(!is_wp_error($result), 'unicode_draft_created');
$created[] = $result['post'];
verify($result['schema'] === 'np-draft-result-v1' && !$result['write_authorized'] &&
    $result['initial']->snapshot->native->post_status === 'draft' &&
    $result['initial']->snapshot->native->post_author === $creator &&
    $result['initial']->snapshot->native->post_title === $first['title'] &&
    $result['initial']->snapshot->native->post_content === '' &&
    $result['initial']->snapshot->native->post_excerpt === '' &&
    count($result['initial']->snapshot->terms) === 1, 'exact_initial_native_and_default_category');
$tables = \NotePress\PairedWork\tables();
foreach ($tables as $table) {
    verify((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE post_id=%d", $result['post'])) === 0,
        'no_paired_adoption');
}
verify(!metadata_exists('post', $result['post'], '_notepress_owner') &&
    !metadata_exists('post', $result['post'], '_notepress_public_source'), 'no_owner_or_source');
$before = $own_posts();
verify(create($first) == $result && $lookup($first) == $result && $own_posts() === $before, 'exact_repeat_no_draft');
$selected = \NotePress\PairedWork\read_operation($site, $result['post'], $first['operation_id'], request_hash($first));
verify($selected == $result, 'known_id_original_recovery');
$first_hash = request_hash($first);
wp_set_current_user($other);
refused(read_operation($site, $first['operation_id'], $first_hash), 'pending', 503);
wp_set_current_user($creator);
verify(wp_update_post(['ID' => $result['post'], 'post_title' => 'TESTONLY later native title']) === $result['post'],
    'native_unmanaged_edit');
$drifted = $own_posts();
verify(create($first) == $result && $lookup($first) == $result && $own_posts() === $drifted,
    'historical_creation_does_not_restore_title');
$checks[] = 'creator_without_publish_rights_creates_one_unicode_native_draft_and_recovers_exact_history';

$changed = $first;
$changed['title'] .= ' changed';
refused(create($changed), 'operation_payload_conflict');
foreach (['actor', 'site', 'post', 'schema', 'extra', 'title'] as $field) {
    $invalid = $request('invalid-' . $field);
    $invalid[$field] = match ($field) {
        'actor' => $other, 'site' => 'np-home-sha256:' . str_repeat('0', 64), 'post' => $result['post'],
        'schema' => 'np-work-request-v1', 'extra' => true, default => '',
    };
    refused(create($invalid), 'draft_request_invalid', 422);
}
verify($own_posts() === $drifted, 'wrong_requests_never_create');
$checks[] = 'wrong_payload_identity_existing_post_and_invalid_title_refuse_without_new_article';

$failed = $request('before-id');
$captured = null;
$throw_before_return = static function ($post_id, $post, $update) use (&$captured, $creator) {
    if (!$update && (int) $post->post_author === $creator) {
        $captured = $post_id;
        get_post($post_id);
        verify(wp_cache_get($post_id, 'posts') instanceof \WP_Post, 'cache_exists_before_id_return');
        throw new \RuntimeException('TESTONLY before core returns ID');
    }
};
add_action('wp_after_insert_post', $throw_before_return, 10, 3);
try {
    verify(is_wp_error(create($failed)), 'before_id_failure_returned');
} finally {
    remove_action('wp_after_insert_post', $throw_before_return, 10);
}
$proof = $lookup($failed);
verify(is_int($captured) && !get_post($captured) && wp_cache_get($captured, 'posts') === false &&
    $proof['schema'] === 'np-operation-refusal-v1' && $proof['post'] === 0 &&
    $proof['action'] === 'create-draft' && $proof['outcome'] === 'not-committed' &&
    $own_posts() === $drifted, 'pre_return_rollback_full_cache_and_original_proof');
verify(is_wp_error(create($failed)) && $lookup($failed) === $proof && $own_posts() === $drifted,
    'refused_original_is_terminal');
$checks[] = 'failure_before_core_returns_id_rolls_back_draft_and_caches_then_certifies_only_original_noncommit';

$pending = $request('existing-pending');
verify($wpdb->insert($operations, ['actor_id' => $creator, 'operation_id' => $pending['operation_id'],
    'site_binding' => $site, 'post_id' => 0, 'request_hash' => request_hash($pending), 'state' => 'pending']) === 1,
    'owned_pending_fixture');
refused(create($pending), 'pending', 503);
refused($lookup($pending), 'pending', 503);
verify($own_posts() === $drifted &&
    $wpdb->get_var($wpdb->prepare("SELECT state FROM $operations WHERE actor_id=%d AND operation_id=%s",
        $creator, $pending['operation_id'])) === 'pending', 'pending_not_certified');
$killed = $request('killed');
$original = $wpdb;
$kill_once = false;
$kill = static function ($query) use (&$kill_once, $original) {
    global $wpdb;
    if (!$kill_once && str_starts_with($query, "INSERT INTO `{$wpdb->posts}`")) {
        $kill_once = true;
        $selected = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
        verify($selected !== (int) $original->get_var('SELECT CONNECTION_ID()'), 'dedicated_selected_connection');
        verify($original->query('KILL CONNECTION ' . $selected) !== false, 'selected_kill');
    }
    return $query;
};
add_filter('query', $kill);
try {
    verify(is_wp_error(create($killed)), 'killed_request_refuses');
} finally {
    remove_filter('query', $kill);
}
verify($kill_once && $own_posts() === $drifted, 'killed_draft_never_commits');
refused($lookup($killed), 'pending', 503);
$checks[] = 'existing_pending_and_killed_dedicated_connection_never_become_false_noncommit_or_extra_draft';

foreach ([false, true] as $negative) {
    $lost = $request($negative ? 'lost-negative' : 'lost-positive');
    $committed = false;
    $lose_commit = static function ($query) use (&$committed) {
        if ($query === 'COMMIT' && !$committed) {
            $committed = true;
            \NotePress\Storage\sql('COMMIT');
            throw new \RuntimeException('TESTONLY actual COMMIT acknowledgment lost');
        }
        return $query;
    };
    add_filter('query', $lose_commit);
    if ($negative) {
        add_action('wp_after_insert_post', $throw_before_return, 10, 3);
    }
    try {
        $unknown = create($lost);
        verify(is_wp_error($unknown) && $unknown->get_error_code() === 'notepress_internal_pending' &&
            $unknown->get_error_data()['outcome'] === 'unknown' && $committed, 'lost_commit_is_unknown');
    } finally {
        remove_filter('query', $lose_commit);
        remove_action('wp_after_insert_post', $throw_before_return, 10);
    }
    $known = $lookup($lost);
    verify(!is_wp_error($known) && $known['schema'] ===
        ($negative ? 'np-operation-refusal-v1' : 'np-draft-result-v1'), 'actual_original_commit_recovery');
    if (!$negative) {
        $created[] = $known['post'];
    }
}
$checks[] = 'lost_positive_and_negative_real_commit_confirmations_recover_original_results_without_replacement';

$revoked = $request('revoked');
$cap_key = wp_get_current_user()->cap_key;
$cap_before = get_user_meta($creator, $cap_key, true);
$revoke = static function ($post_id, $post, $update) use ($creator, $cap_key) {
    global $wpdb;
    if (!$update && (int) $post->post_author === $creator) {
        verify($wpdb->update($wpdb->usermeta, ['meta_value' => serialize([])],
            ['user_id' => $creator, 'meta_key' => $cap_key]) === 1, 'own_permission_in_transaction');
    }
};
add_action('wp_after_insert_post', $revoke, 10, 3);
try {
    refused(create($revoked), 'permission_authority_changed');
} finally {
    remove_action('wp_after_insert_post', $revoke, 10);
}
clean_user_cache($creator);
wp_set_current_user(0);
wp_set_current_user($creator);
verify(get_user_meta($creator, $cap_key, true) === $cap_before &&
    $lookup($revoked)['schema'] === 'np-operation-refusal-v1', 'permission_rollback_and_no_creation');
$checks[] = 'current_creation_permission_is_rechecked_and_same_transaction_revocation_rolls_back';

$parallel = $request('parallel');
$pipes = [];
$first_process = proc_open([PHP_BINARY, __FILE__, 'worker'],
    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
verify(is_resource($first_process), 'first_worker');
fwrite($pipes[0], wp_json_encode(['run' => $run, 'request' => $parallel, 'hold' => true]));
fclose($pipes[0]);
verify(trim(fgets($pipes[1])) === 'READY', 'first_holds_original_operation_before_insert');
$other_pipes = [];
$second_process = proc_open([PHP_BINARY, __FILE__, 'worker'],
    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $other_pipes);
verify(is_resource($second_process), 'second_worker');
fwrite($other_pipes[0], wp_json_encode(['run' => $run, 'request' => $parallel, 'hold' => false]));
fclose($other_pipes[0]);
$outputs = [];
foreach ([[$first_process, $pipes], [$second_process, $other_pipes]] as [$process, $handles]) {
    $stdout = stream_get_contents($handles[1]);
    $stderr = stream_get_contents($handles[2]);
    fclose($handles[1]);
    fclose($handles[2]);
    verify(proc_close($process) === 0 && $stderr === '', 'worker_completed');
    $outputs[] = json_decode($stdout, true, 32, JSON_THROW_ON_ERROR);
}
verify($outputs[0]['result'] === $outputs[1]['result'] &&
    $outputs[1]['started'] < $outputs[0]['finished'] &&
    $outputs[1]['finished'] >= $outputs[0]['finished'], 'actual_overlap_same_original_and_result');
$created[] = $outputs[0]['result']['post'];
verify(count(array_filter($own_posts(), static fn($post) => $post['post_type'] === 'post')) === 3 &&
    count(array_unique($created)) === 3, 'three_successful_originals_only');
$checks[] = 'real_parallel_same_operation_creates_exactly_one_native_draft';

echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
    'site' => $site, 'actor' => $creator, 'other' => $other, 'created' => $created,
    'first_request' => $first, 'checks' => $checks]) . "\n";
