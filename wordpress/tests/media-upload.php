<?php
declare(strict_types=1);

namespace NotePress\Tests\MediaUpload;

use function NotePress\MediaUpload\{execute, request_hash};

if (PHP_SAPI !== 'cli' || getenv('NOTEPRESS_TEST_ONLY') !== '1' || !getenv('WP_ROOT')) {
    throw new \RuntimeException('TESTONLY isolated WordPress CLI required');
}
require rtrim(getenv('WP_ROOT'), '/') . '/wp-load.php';
if (DB_NAME !== 'notepress_test' || home_url('/') !== 'http://127.0.0.1:18086/' ||
    !function_exists('NotePress\\MediaUpload\\execute') ||
    hash_file('sha256', (new \ReflectionFunction('NotePress\\MediaUpload\\execute'))->getFileName()) !==
        hash_file('sha256', dirname(__DIR__) . '/notepress/media-upload.php')) {
    throw new \RuntimeException('TESTONLY installed media candidate required');
}

function verify($condition, $reason) {
    if (!$condition) {
        throw new \RuntimeException('TESTONLY assertion: ' . $reason);
    }
}

function failed($value, $status = null) {
    verify(is_wp_error($value) && ($status === null || ($value->get_error_data()['status'] ?? null) === $status),
        'expected_refusal_' . ($status ?? 'any'));
}

function lookup($request) {
    return \NotePress\PairedWork\read_operation($request['site'], $request['post'],
        $request['operation_id'], request_hash($request));
}

function abandon($request) {
    return execute(['schema' => 'np-media-abandon-request-v1', 'site' => $request['site'],
        'actor' => $request['actor'], 'post' => $request['post'], 'operation_id' => $request['operation_id'],
        'request_hash' => request_hash($request)], true);
}

function file_faults($request, $own_attachments, $expected_count) {
    $damaged = $request('short-write');
    $shortened = false;
    $shorten = static function ($upload) use (&$shortened) {
        verify(isset($upload['file']) && str_contains(basename($upload['file']), 'notepress-'), 'own_short_write_target');
        $partial = substr(file_get_contents($upload['file']), 0, -12);
        verify(file_put_contents($upload['file'], $partial) === strlen($partial), 'injected_partial_png');
        $shortened = true;
        return $upload;
    };
    add_filter('wp_handle_upload', $shorten);
    try {
        $failure = execute($damaged);
        verify($shortened && is_wp_error($failure) &&
            $failure->get_error_code() === 'notepress_internal_media_file_changed' &&
            $failure->get_error_data()['status'] === 409, 'partial_png_hits_original_byte_validation');
    } finally {
        remove_filter('wp_handle_upload', $shorten);
    }
    failed(lookup($damaged), 503);
    $closed = abandon($damaged);
    verify(!is_wp_error($closed) && $closed['schema'] === 'np-media-abandoned-result-v1' &&
        execute($damaged) == $closed && count($own_attachments()) === $expected_count,
        'partial_file_never_reuploaded');
    $undecodable = $request('undecodable', substr(base64_decode($damaged['bytes'], true), 0, 41));
    $failure = execute($undecodable);
    verify(is_wp_error($failure) && $failure->get_error_code() === 'notepress_internal_media_decode_failed' &&
        $failure->get_error_data()['status'] === 422, 'valid_header_hits_actual_decoder_refusal');
    failed(lookup($undecodable), 503);
    verify(abandon($undecodable)['schema'] === 'np-media-abandoned-result-v1' &&
        count($own_attachments()) === $expected_count, 'no_attachment_or_automatic_replay_after_decode_refusal');
}

if (($argv[1] ?? '') === 'worker') {
    $job = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
    wp_set_current_user($job['request']['actor']);
    verify(wp_get_current_user()->user_login === $job['run'] . '-uploader', 'own_worker');
    if (in_array($job['hold'], ['file', 'timeout'], true)) {
        add_filter('wp_upload_bits', static function ($value) use ($job) {
            echo "READY\n";
            flush();
            usleep($job['hold'] === 'timeout' ? 3500000 : 800000);
            return $value;
        });
    } elseif ($job['hold'] === 'reservation') {
        $starts = 0;
        add_filter('query', static function ($query) use (&$starts) {
            if ($query === 'START TRANSACTION' && ++$starts === 2) {
                echo "READY\n";
                flush();
                usleep(800000);
            }
            return $query;
        });
    }
    $value = $job['action'] === 'abandon' ? abandon($job['request']) : execute($job['request']);
    echo wp_json_encode(['error' => is_wp_error($value), 'result' => $value]) . "\n";
    exit;
}

global $wpdb;
$run = 'np-media-' . bin2hex(random_bytes(5));
$actor = wp_insert_user(['user_login' => $run . '-uploader',
    'user_pass' => wp_generate_password(48, true, true), 'role' => 'author']);
$other = wp_insert_user(['user_login' => $run . '-other',
    'user_pass' => wp_generate_password(48, true, true), 'role' => 'contributor']);
verify(is_int($actor) && is_int($other), 'new_actors');
$user = new \WP_User($actor);
$user->add_cap('publish_posts', false);
wp_set_current_user($actor);
verify(current_user_can('upload_files') && !current_user_can('publish_posts'), 'upload_without_publish');
$parent = wp_insert_post(['post_author' => $actor, 'post_status' => 'draft', 'post_type' => 'post',
    'post_title' => 'TESTONLY image parent', 'post_content' => '<p>TESTONLY image upload baseline</p>'], true);
$foreign = wp_insert_post(['post_author' => $other, 'post_status' => 'draft', 'post_type' => 'post',
    'post_title' => 'TESTONLY foreign media parent'], true);
verify(is_int($parent) && is_int($foreign), 'own_article_fixtures');
$site = \NotePress\site_binding()['id'];
$operations = \NotePress\Storage\table();
$chunk = static fn($name, $data) => pack('N', strlen($data)) . $name . $data . pack('N', crc32($name . $data));
$pixels = '';
for ($row = 0; $row < 240; $row++) {
    $pixels .= "\0";
    for ($column = 0; $column < 320; $column++) {
        $pixels .= pack('CCC', $column % 256, $row, 73);
    }
}
$bytes = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 320, 240, 8, 2, 0, 0, 0)) .
    $chunk('IDAT', gzcompress($pixels)) . $chunk('IEND', '');
unset($pixels);
$request = static function ($label, $data = null) use ($run, $site, $actor, $parent, $bytes) {
    $data = $data ?? $bytes;
    $state = \NotePress\Snapshot\read_native_state($site, $parent);
    verify(!is_wp_error($state), 'current_parent_base');
    return ['schema' => 'np-media-upload-request-v1', 'action' => 'upload-image', 'site' => $site,
        'actor' => $actor, 'post' => $parent, 'operation_id' => $run . '-' . $label,
        'expected_epoch' => 0, 'expected_revision' => 0, 'base' => $state['fingerprint'],
        'mime' => 'image/png', 'length' => strlen($data), 'sha256' => hash('sha256', $data),
        'bytes' => base64_encode($data)];
};
$own_attachments = static function () use ($wpdb, $actor) {
    return $wpdb->get_col($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE post_author=%d AND post_type='attachment' ORDER BY ID", $actor));
};
$parent_before = $wpdb->get_results($wpdb->prepare(
    "SELECT * FROM {$wpdb->posts} WHERE ID IN (%d,%d) ORDER BY ID", $parent, $foreign), ARRAY_A);
$checks = [];
$requests = [];
$created = [];

if (($argv[1] ?? '') === 'file-faults') {
    file_faults($request, $own_attachments, 0);
    echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
        'actor' => $actor, 'other' => $other, 'site' => $site, 'parent' => $parent, 'foreign' => $foreign,
        'created' => [], 'checks' => ['partial_png_reaches_original_byte_hash_refusal_and_valid_header_reaches_actual_decode_refusal']]) . "\n";
    exit;
}

$first = $request('first');
$requests['first'] = $first;
$result = execute($first);
verify(!is_wp_error($result) && $result['schema'] === 'np-media-upload-result-v1', 'first_upload_succeeds');
$created[] = $result['attachment'];
verify($result['reference'] === 'notepress-media:' . $result['attachment'] &&
    $result['request']->sha256 === hash('sha256', $bytes) &&
    $result['media']->source->sha256 === hash('sha256', $bytes) &&
    count($result['media']->variants) > 0 && (int) get_post($result['attachment'])->post_parent === $parent,
    'actual_image_bytes_all_variants_and_parent');
$current = \NotePress\Snapshot\attachment($result['attachment'], wp_get_upload_dir());
$full = \NotePress\Snapshot\media([$result['attachment'] => array_keys($current['candidates'])], 0, wp_get_upload_dir())[0];
verify($full == $result['media'] && execute($first) == $result && lookup($first) == $result &&
    abandon($first) == $result && count($own_attachments()) === 1, 'exact_success_recovery_no_repeat');
$checks[] = 'new_image_complete_variants_provenance_and_exact_original_recovery_without_publication';

foreach ([
    ['actor', $other], ['post', $foreign], ['site', str_repeat('0', 64)],
    ['expected_epoch', 1], ['expected_revision', 1], ['base', 'np-native-state-v1:sha256:' . str_repeat('0', 64)],
    ['sha256', str_repeat('0', 64)], ['mime', 'image/jpeg'], ['length', strlen($bytes) - 1],
    ['bytes', base64_encode($bytes) . "\n"], ['filename', '../private.png'],
    ['mime', 'image/gif'], ['length', 5242881],
] as $index => [$key, $value]) {
    $invalid = $request('invalid-' . $index);
    $invalid[$key] = $value;
    failed(execute($invalid));
    verify(count($own_attachments()) === 1, 'invalid_no_attachment');
}
$bomb = $request('pixel-budget', "\x89PNG\r\n\x1a\n" .
    $chunk('IHDR', pack('NNCCCCC', 8192, 8192, 8, 2, 0, 0, 0)) . $chunk('IEND', ''));
failed(execute($bomb), 422);
verify(count($own_attachments()) === 1, 'pixel_budget_before_decode_or_file_effects');
$changed = $first;
$changed['expected_revision'] = 1;
failed(execute($changed), 409);
$without_upload = $request('no-upload');
$without_upload['actor'] = $other;
$without_upload['post'] = $foreign;
wp_set_current_user($other);
$without_upload['base'] = \NotePress\Snapshot\read_native_state($site, $foreign)['fingerprint'];
failed(execute($without_upload), 403);
wp_set_current_user($actor);
verify(count($own_attachments()) === 1, 'current_identity_and_permission_no_write');
$checks[] = 'request_identity_article_epoch_revision_base_bytes_type_and_current_upload_permission_refuse';

$absent = $request('absent');
$closed = abandon($absent);
verify(!is_wp_error($closed) && $closed['schema'] === 'np-media-abandoned-result-v1' &&
    $closed['attachment'] === null && $closed['files_may_remain'] === true &&
    abandon($absent) == $closed && execute($absent) == $closed && lookup($absent) == $closed &&
    count($own_attachments()) === 1, 'missing_original_fenced_before_delayed_post');
$checks[] = 'explicit_missing_operation_fence_survives_repeat_and_blocks_delayed_original_upload';

file_faults($request, $own_attachments, 1);
$checks[] = 'partial_original_write_and_failed_actual_decode_remain_pending_then_explicitly_close_without_file_rollback';

foreach ([1, 2] as $commit_number) {
    $lost = $request('lost-' . $commit_number);
    $commits = 0;
    $lost_once = false;
    $lose = static function ($query) use (&$commits, &$lost_once, $commit_number) {
        if ($query === 'COMMIT' && ++$commits === $commit_number && !$lost_once) {
            $lost_once = true;
            \NotePress\Storage\sql('COMMIT');
            throw new \RuntimeException('TESTONLY actual media COMMIT acknowledgment lost');
        }
        return $query;
    };
    add_filter('query', $lose);
    try {
        $unknown = execute($lost);
        verify($lost_once && is_wp_error($unknown) && ($unknown->get_error_data()['outcome'] ?? null) === 'unknown',
            'actual_commit_loss_unknown');
    } finally {
        remove_filter('query', $lose);
    }
    if ($commit_number === 1) {
        failed(lookup($lost), 503);
        failed(execute($lost), 503);
        verify(abandon($lost)['schema'] === 'np-media-abandoned-result-v1', 'reservation_lost_no_file_replay');
    } else {
        $known = lookup($lost);
        verify(!is_wp_error($known) && execute($lost) == $known && abandon($lost) == $known,
            'actual_completed_original_only');
        $created[] = $known['attachment'];
    }
}
$checks[] = 'reservation_and_completed_real_commit_acknowledgment_loss_recover_without_another_file_stage';

$closed_lost = $request('lost-abandon');
$closed_commit = false;
$lose_close = static function ($query) use (&$closed_commit) {
    if ($query === 'COMMIT' && !$closed_commit) {
        $closed_commit = true;
        \NotePress\Storage\sql('COMMIT');
        throw new \RuntimeException('TESTONLY actual settlement COMMIT acknowledgment lost');
    }
    return $query;
};
add_filter('query', $lose_close);
try {
    $unknown = abandon($closed_lost);
    verify(is_wp_error($unknown) && ($unknown->get_error_data()['outcome'] ?? null) === 'unknown',
        'settlement_confirmation_loss_stays_unknown');
} finally {
    remove_filter('query', $lose_close);
}
verify($closed_commit && lookup($closed_lost)['schema'] === 'np-media-abandoned-result-v1' &&
    execute($closed_lost) == lookup($closed_lost), 'actual_closed_commit_original_readback_no_delayed_upload');
$checks[] = 'settlement_commit_confirmation_loss_requires_original_readback_and_never_reopens_the_intent';

$killed = $request('killed');
$original = $wpdb;
$kill_once = false;
$kill = static function ($query) use (&$kill_once, $original) {
    global $wpdb;
    if (!$kill_once && str_starts_with($query, "INSERT INTO `{$wpdb->posts}`")) {
        $kill_once = true;
        $connection = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
        verify($connection !== (int) $original->get_var('SELECT CONNECTION_ID()'), 'selected_media_connection');
        verify($original->query('KILL CONNECTION ' . $connection) !== false, 'actual_selected_media_kill');
    }
    return $query;
};
add_filter('query', $kill);
try {
    failed(execute($killed));
} finally {
    remove_filter('query', $kill);
}
failed(lookup($killed), 503);
verify($kill_once && abandon($killed)['schema'] === 'np-media-abandoned-result-v1' &&
    count($own_attachments()) === 2, 'killed_connection_never_reconnects_to_create_attachment');
$checks[] = 'killed_file_stage_connection_preserves_pending_no_attachment_and_explicit_abandoned_result';

foreach (['duplicate', 'abandon-during-file', 'abandon-reservation-gap'] as $case) {
    $parallel = $request($case);
    $pipes = [];
    $process = proc_open([PHP_BINARY, __FILE__, 'worker'],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    verify(is_resource($process), 'media_worker');
    fwrite($pipes[0], wp_json_encode(['run' => $run, 'request' => $parallel, 'action' => 'upload',
        'hold' => $case === 'abandon-reservation-gap' ? 'reservation' : 'file']));
    fclose($pipes[0]);
    verify(trim(fgets($pipes[1])) === 'READY', 'media_worker_at_real_boundary');
    $second = $case === 'duplicate' ? execute($parallel) : abandon($parallel);
    $output = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    verify(proc_close($process) === 0 && $stderr === '', 'media_worker_exit');
    $worker = json_decode(trim($output), true, 32, JSON_THROW_ON_ERROR);
    verify(!$worker['error'] && !is_wp_error($second) &&
        json_decode(wp_json_encode($second), true) === $worker['result'], 'parallel_exact_same_result');
    if ($case === 'abandon-reservation-gap') {
        verify($second['schema'] === 'np-media-abandoned-result-v1', 'settlement_wins_unlocked_reservation_gap');
    } else {
        verify($second['schema'] === 'np-media-upload-result-v1', 'file_lock_wins_and_only_one_attachment');
        $created[] = $second['attachment'];
    }
}
verify(count($own_attachments()) === 4, 'only_four_successful_attachments_total');
$checks[] = 'real_same_operation_upload_and_settlement_competition_preserves_one_result_and_fences_the_reservation_gap';

$timed = $request('lock-timeout');
$pipes = [];
$process = proc_open([PHP_BINARY, __FILE__, 'worker'],
    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
verify(is_resource($process), 'timeout_worker');
fwrite($pipes[0], wp_json_encode(['run' => $run, 'request' => $timed, 'action' => 'upload', 'hold' => 'timeout']));
fclose($pipes[0]);
verify(trim(fgets($pipes[1])) === 'READY', 'timeout_worker_holds_original_row');
$timeout = abandon($timed);
verify(is_wp_error($timeout) && ($timeout->get_error_data()['outcome'] ?? null) === 'unknown',
    'lock_timeout_does_not_settle_or_replace');
$output = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
verify(proc_close($process) === 0 && $stderr === '', 'timeout_worker_finishes');
$worker = json_decode(trim($output), true, 32, JSON_THROW_ON_ERROR);
$timed_result = lookup($timed);
verify(!$worker['error'] && !is_wp_error($timed_result) &&
    json_decode(wp_json_encode($timed_result), true) === $worker['result'] &&
    abandon($timed) == $timed_result, 'original_completed_after_timeout_exact');
$created[] = $timed_result['attachment'];
$checks[] = 'real_row_lock_timeout_stays_unknown_until_original_success_is_read_without_replacement';

$revoked = $request('revoked');
$cap_key = wp_get_current_user()->cap_key;
$cap_before = get_user_meta($actor, $cap_key, true);
$revoked_once = false;
$revoke = static function ($post_id) use ($actor, $cap_key, &$revoked_once) {
    global $wpdb;
    $post = get_post($post_id);
    if ($post && $post->post_type === 'attachment' && (int) $post->post_author === $actor) {
        $revoked_once = true;
        verify($wpdb->update($wpdb->usermeta, ['meta_value' => serialize([])],
            ['user_id' => $actor, 'meta_key' => $cap_key]) === 1, 'own_upload_permission_fault');
    }
};
add_action('add_attachment', $revoke);
try {
    failed(execute($revoked));
} finally {
    remove_action('add_attachment', $revoke);
}
verify($revoked_once && get_user_meta($actor, $cap_key, true) === $cap_before &&
    abandon($revoked)['schema'] === 'np-media-abandoned-result-v1' && count($own_attachments()) === 5,
    'permission_and_attachment_rollback_preserves_file_unknown');
$checks[] = 'permission_revocation_inside_file_stage_rolls_back_attachment_authority_and_keeps_file_effects_explicit';

$jpeg_path = sys_get_temp_dir() . '/' . $run . '-fixture.jpg';
$editor = wp_get_image_editor(get_attached_file($result['attachment']));
verify(!is_wp_error($editor), 'fixture_core_editor');
$jpeg = $editor->save($jpeg_path, 'image/jpeg');
unset($editor);
verify(!is_wp_error($jpeg) && is_file($jpeg_path), 'retained_jpeg_fixture');
$jpeg_request = $request('jpeg', file_get_contents($jpeg_path));
$jpeg_request['mime'] = 'image/jpeg';
$jpeg_result = execute($jpeg_request);
verify(!is_wp_error($jpeg_result) && $jpeg_result['media']->mime === 'image/jpeg' &&
    $jpeg_result['media']->source->sha256 === $jpeg_request['sha256'], 'actual_jpeg_upload_decode_and_manifest');
$created[] = $jpeg_result['attachment'];
$checks[] = 'jpeg_uses_the_same_validated_file_and_original_result_contract';

$anchor = get_post_meta($result['attachment'], '_notepress_upload', true);
verify($wpdb->update($wpdb->postmeta, ['meta_value' => '{}'],
    ['post_id' => $result['attachment'], 'meta_key' => '_notepress_upload']) === 1, 'own_anchor_fault');
try {
    failed(lookup($first));
} finally {
    verify($wpdb->update($wpdb->postmeta, ['meta_value' => $anchor],
        ['post_id' => $result['attachment'], 'meta_key' => '_notepress_upload']) === 1, 'own_anchor_restore');
}
verify($wpdb->insert($wpdb->postmeta, ['post_id' => $result['attachment'],
    'meta_key' => '_notepress_upload', 'meta_value' => $anchor]) === 1, 'own_duplicate_provenance');
$duplicate_id = $wpdb->insert_id;
try {
    failed(lookup($first));
} finally {
    verify($wpdb->delete($wpdb->postmeta, ['meta_id' => $duplicate_id]) === 1, 'own_duplicate_remove');
}
verify(lookup($first) == $result, 'restored_original_anchor_exact');
$corrupt_pending = $request('corrupt-pending');
verify($wpdb->insert($operations, ['actor_id' => $actor, 'operation_id' => $corrupt_pending['operation_id'],
    'site_binding' => $site, 'post_id' => $parent, 'request_hash' => request_hash($corrupt_pending),
    'state' => 'pending', 'result_json' => 'null']) === 1, 'own_corrupt_pending');
failed(abandon($corrupt_pending));
verify($wpdb->get_var($wpdb->prepare("SELECT state FROM $operations WHERE actor_id=%d AND operation_id=%s",
    $actor, $corrupt_pending['operation_id'])) === 'pending', 'corrupt_pending_not_overwritten');
$checks[] = 'missing_corrupt_or_duplicate_provenance_and_corrupt_pending_cannot_become_a_valid_result';

verify($wpdb->get_results($wpdb->prepare(
    "SELECT * FROM {$wpdb->posts} WHERE ID IN (%d,%d) ORDER BY ID", $parent, $foreign), ARRAY_A) === $parent_before,
    'both_parent_articles_unchanged');
foreach (\NotePress\PairedWork\tables() as $table) {
    verify((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE post_id=%d", $parent)) === 0,
        'upload_does_not_adopt_or_write_shared_work');
}
foreach ($requests as &$saved_request) {
    unset($saved_request['bytes']);
}
unset($saved_request);
echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
    'actor' => $actor, 'other' => $other, 'site' => $site, 'parent' => $parent, 'foreign' => $foreign,
    'created' => $created, 'requests' => $requests, 'checks' => $checks]) . "\n";
