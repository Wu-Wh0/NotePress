<?php
declare(strict_types=1);

namespace NotePress\Tests\PairedWork;

use function NotePress\PairedWork\{save_work, read_work, read_operation, request_hash, tables};

if (!isset($request_for, $state, $run, $actors, $posts) || ($argv[1] ?? '') !== 'publication') {
    throw new \RuntimeException('TESTONLY paired-work publication fixtures required');
}

$checks = [];
$adopt_for = static function ($selected, $suffix) use ($request_for, $site) {
    $request = $request_for($selected, $suffix);
    $observed = \NotePress\Snapshot\read_native_state($site, $selected);
    $request['content']['terms']['category'] = array_values(array_map(
        static fn($term) => $term->term_id,
        array_filter($observed['snapshot']->terms, static fn($term) => $term->taxonomy === 'category')
    ));
    $request['expected_content_digest'] = \NotePress\Content\prepare($site, $selected, $request['content'])['content_digest'];
    return $request;
};
$publish_for = static function ($selected, $suffix) use ($site, $run) {
    $current = read_work($site, $selected);
    verify(!is_wp_error($current) && $current['authority']['state'] === 'active', 'active_publication_input');
    return ['schema' => 'np-work-request-v1', 'action' => 'publish-work', 'site' => $site,
        'actor' => get_current_user_id(), 'post' => $selected, 'operation_id' => $run . '-' . $suffix,
        'expected_epoch' => $current['authority']['writer_epoch'], 'expected_revision' => $current['work']['revision'],
        'expected_content_digest' => $current['work']['content_digest'], 'base' => $current['current']['fingerprint'],
        'content' => null];
};
$publication_state = static function () use ($state, $wpdb) {
    return hash('sha256', serialize([$state(),
        $wpdb->get_results("SELECT * FROM {$wpdb->options} WHERE option_name IN ('cron','fresh_site') ORDER BY option_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$wpdb->term_taxonomy} WHERE taxonomy='category' ORDER BY term_taxonomy_id", ARRAY_A)]));
};
$verify_core_rollback = static function ($rejected_publish) use ($posts, $publication_state) {
    $caught = false;
    $blocked = false;
    $failed_revisions = [];
    $capture = static function ($selected, $post, $update) use ($posts, &$failed_revisions) {
        if (!$update && $post->post_type === 'revision' && (int) $post->post_parent === $posts['rollback']) {
            verify(get_post($selected) instanceof \WP_Post, 'actual_new_revision_cached_before_failure');
            $failed_revisions[] = $selected;
        }
    };
    $sql_failure = static function ($selected) use ($posts, &$caught, &$blocked, &$failed_revisions) {
        global $wpdb;
        if ($selected === $posts['rollback']) {
            verify(count($failed_revisions) > 0, 'at_least_one_new_revision_before_sql_failure');
            foreach ($failed_revisions as $revision_id) {
                $cached = wp_cache_get($revision_id, 'posts');
                verify(is_object($cached) && (int) $cached->ID === $revision_id &&
                    (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID=$revision_id") === 1,
                    'new_revision_exists_in_database_and_same_request_cache');
            }
            try {
                $wpdb->query('TESTONLY actual invalid core SQL');
            } catch (\Throwable $failure) {
                $caught = true;
            }
            try {
                $wpdb->query("UPDATE {$wpdb->posts} SET post_excerpt='TESTONLY forbidden continuation' WHERE ID=$selected");
            } catch (\Throwable $failure) {
                $blocked = true;
            }
        }
    };
    $before = $publication_state();
    add_action('wp_insert_post', $capture, 1, 3);
    add_action('wp_after_insert_post', $sql_failure, 20);
    try {
        $failed = save_work($rejected_publish);
    } finally {
        remove_action('wp_after_insert_post', $sql_failure, 20);
        remove_action('wp_insert_post', $capture, 1);
    }
    verify(is_wp_error($failed) && $caught && $blocked && count($failed_revisions) > 0 &&
        $publication_state() === $before && get_post($posts['rollback'])->post_status === 'draft',
        'caught_core_sql_failure_cannot_resume_or_commit');
    global $wpdb;
    foreach ($failed_revisions as $revision_id) {
        verify(get_post($revision_id) === null &&
            (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID=$revision_id") === 0,
            'rolled_back_revision_absent_from_database_and_same_request_cache');
    }
};
if (($argv[2] ?? '') === 'cache-regression') {
    verify(!is_wp_error(save_work($adopt_for($posts['rollback'], 'cache-adopt'))), 'cache_fixture_adopted');
    $verify_core_rollback($publish_for($posts['rollback'], 'cache-publication'));
    echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
        'actor' => $actors['owner'], 'actors' => $actors, 'posts' => $posts, 'images' => $images, 'term' => $term_id,
        'checks' => ['caught_core_sql_error_after_real_revision_clears_database_and_same_request_cache' => true]]) . "\n";
    return;
}
$adopt = $adopt_for($post_id, 'pub-adopt');
verify(!is_wp_error(save_work($adopt)), 'complete_work_adopted');
verify(read_work($site, $post_id)['public_source'] === null, 'adoption_is_not_publication');
$publish = $publish_for($post_id, 'publish-first');
$published = save_work($publish);
verify(!is_wp_error($published) && $published['schema'] === 'np-publication-result-v1' &&
    $published['post'] === $post_id && $published['revision'] === 2 && $published['status'] === 'publish',
    'actual_first_publication_same_id');
$current = read_work($site, $post_id);
verify($current['comparison'] === 'matches' && $current['public_source']['current'] === true &&
    $current['public_source']['operation'] === $published &&
    $current['public_source']['version']['content']->markdown === $current['work']['content']->markdown &&
    get_post($post_id)->post_content === $current['work']['content']->html &&
    str_contains(get_post($post_id)->post_content, '<math') &&
    str_contains(get_post($post_id)->post_content, wp_get_attachment_url($images['work'])) &&
    get_permalink($post_id) === $published['link'] && !current_user_can('edit_post', $post_id),
    'real_kses_formula_image_status_source_and_link_readback');
$stable = $publication_state();
verify(save_work($publish) === $published && $publication_state() === $stable, 'historical_replay_is_read_only');
verify(update_post_meta($post_id, '_NOTEPRESS_PUBLISHED_OPERATION', 'TESTONLY forged') === false &&
    wp_update_post(['ID' => $post_id, 'post_content' => 'TESTONLY native bypass'], true) instanceof \WP_Error &&
    $publication_state() === $stable, 'native_source_and_article_guards_remain_closed');
$checks['same_id_first_publication_exact_recovery_and_native_guards'] = true;

$save = $adopt;
$save['action'] = 'save-work';
$save['operation_id'] = $run . '-new-private-work';
$save['expected_epoch'] = 1;
$save['expected_revision'] = 2;
$save['base'] = $current['work']['base'];
$save['content']['markdown'] .= "\n\nTESTONLY new unpublished paragraph";
$save['expected_content_digest'] = \NotePress\Content\prepare($site, $post_id, $save['content'])['content_digest'];
verify(!is_wp_error(save_work($save)), 'new_work_saved_after_publication');
$current = read_work($site, $post_id);
verify($current['public_source']['operation'] === $published && $current['public_source']['current'] &&
    $current['work']['content_digest'] !== $current['public_source']['version']['content_digest'] &&
    !str_contains(get_post($post_id)->post_content, 'new unpublished paragraph'), 'work_save_does_not_advance_source');
$rollback_adopt = $adopt_for($posts['rollback'], 'pub-rollback-adopt');
verify(!is_wp_error(save_work($rollback_adopt)), 'rollback_fixture_owned');
$reentry = [];
$nested = static function ($data, $postarr) use ($post_id, $posts, &$reentry) {
    if ((int) ($postarr['ID'] ?? 0) === $post_id) {
        $reentry[] = wp_update_post($postarr, true);
        $reentry[] = wp_update_post(['ID' => $posts['rollback'], 'post_content' => 'TESTONLY another object'], true);
    }
    return $data;
};
add_filter('wp_insert_post_data', $nested, 20, 2);
try {
    $updated = save_work($publish_for($post_id, 'publish-update'));
} finally {
    remove_filter('wp_insert_post_data', $nested, 20);
}
verify(!is_wp_error($updated) && $updated['post'] === $post_id && $updated['revision'] === 4 &&
    count($reentry) === 2 && is_wp_error($reentry[0]) && is_wp_error($reentry[1]) &&
    str_contains(get_post($post_id)->post_content, 'new unpublished paragraph') &&
    read_work($site, $post_id)['public_source']['operation'] === $updated,
    'same_id_update_cannot_lend_consumed_context');
verify(read_operation($site, $post_id, $publish['operation_id'], request_hash($publish)) === $published,
    'older_publication_stays_exact_after_update');
$checks['private_work_and_public_source_are_separate_and_update_context_is_single_use'] = true;

$rejected_publish = $publish_for($posts['rollback'], 'publication-failed');
foreach (['veto', 'filtered-content', 'source-pointer-write'] as $fault_kind) {
    $before = $publication_state();
    $veto = static fn($empty, $postarr) => (int) ($postarr['ID'] ?? 0) === $posts['rollback'] ? true : $empty;
    $filter = static function ($data, $postarr) use ($posts) {
        if ((int) ($postarr['ID'] ?? 0) === $posts['rollback']) {
            $data['post_content'] = 'TESTONLY filtered loss';
        }
        return $data;
    };
    $fault = static function ($query) {
        return str_starts_with($query, 'INSERT INTO ') && str_contains($query, "'_notepress_published_operation'") ?
            'TESTONLY invalid pointer write' : $query;
    };
    $hook = match ($fault_kind) {
        'veto' => ['wp_insert_post_empty_content', $veto, 5, 2],
        'filtered-content' => ['wp_insert_post_data', $filter, 20, 2],
        default => ['query', $fault, 10, 1],
    };
    add_filter(...$hook);
    try {
        verify(is_wp_error(save_work($rejected_publish)), 'publication_fault_refused_' . $fault_kind);
    } finally {
        remove_filter($hook[0], $hook[1], $hook[2]);
    }
    verify($publication_state() === $before && get_post($posts['rollback'])->post_status === 'draft' &&
        get_option('cron') === maybe_unserialize($wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='cron'")),
        'all_sql_and_same_request_cache_rolled_back_' . $fault_kind);
}
$checks['filter_veto_content_loss_and_pointer_failure_rollback_every_sql_participant'] = true;

$before = $publication_state();
$invalid = $rejected_publish;
$invalid['content'] = $rollback_adopt['content'];
refusal(save_work($invalid), 'invalid_request', 422);
$pointer = ['schema' => 'np-public-source-v1', 'actor' => $actors['owner'],
    'operation_id' => $rollback_adopt['operation_id']];
verify($wpdb->insert($wpdb->postmeta, ['post_id' => $posts['rollback'],
    'meta_key' => '_notepress_published_operation', 'meta_value' => wp_json_encode($pointer)]) === 1,
    'new_fixture_fake_source_pointer');
$fake_state = $publication_state();
verify(is_wp_error(read_work($site, $posts['rollback'])) && is_wp_error(save_work($rejected_publish)) &&
    $publication_state() === $fake_state, 'work_save_result_cannot_qualify_or_be_overwritten_as_publication');
verify($wpdb->delete($wpdb->postmeta, ['post_id' => $posts['rollback'],
    'meta_key' => '_notepress_published_operation']) === 1 && $publication_state() === $before,
    'remove_only_new_fixture_fake_pointer');
$suspended = wp_suspend_cache_invalidation(true);
try {
    refusal(save_work($rejected_publish), 'publication_context_unsupported', 503);
} finally {
    wp_suspend_cache_invalidation($suspended);
}
verify($publication_state() === $before, 'unsupported_cache_context_has_no_writes');
$empty_category = $request_for($posts['legacy'], 'publication-empty-category');
verify(!is_wp_error(save_work($empty_category)), 'explicit_empty_category_work_retained');
$before_empty = $publication_state();
verify(is_wp_error(save_work($publish_for($posts['legacy'], 'publication-empty-category-refuse'))) &&
    $publication_state() === $before_empty, 'core_default_category_cannot_silently_change_work_intent');
$checks['source_proof_request_and_native_context_cannot_be_inferred_or_bypassed'] = true;

$verify_core_rollback($rejected_publish);
$checks['caught_core_sql_error_poison_and_rollback_cache_are_fail_closed'] = true;

$before = $publication_state();
$original_connection = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
$original = $wpdb;
$killed = 0;
$kill = static function ($query) use ($original, $original_connection, &$killed) {
    global $wpdb;
    if (!$killed && str_starts_with($query, 'INSERT INTO ' . tables()['versions'])) {
        $killed = (int) $wpdb->get_var('SELECT CONNECTION_ID()');
        verify($killed > 0 && $killed !== $original_connection, 'publication_dedicated_connection');
        verify($original->query('KILL CONNECTION ' . $killed) !== false, 'kill_only_publication_connection');
    }
    return $query;
};
add_filter('query', $kill);
try {
    verify(is_wp_error(save_work($rejected_publish)), 'publication_disconnect_refused');
} finally {
    remove_filter('query', $kill);
}
verify($killed > 0 && $publication_state() === $before, 'disconnect_rolls_back_native_and_provenance');
$after_commit = false;
$lost = static function ($query) use (&$after_commit) {
    if ($query === 'COMMIT') {
        $after_commit = true;
    } elseif ($after_commit && str_starts_with($query, 'SELECT * FROM ' . \NotePress\Storage\table())) {
        throw new \RuntimeException('TESTONLY lost publication confirmation');
    }
    return $query;
};
add_filter('query', $lost);
try {
    refusal(save_work($rejected_publish), 'pending', 503);
} finally {
    remove_filter('query', $lost);
}
$recovered = read_operation($site, $posts['rollback'], $rejected_publish['operation_id'], request_hash($rejected_publish));
verify(!is_wp_error($recovered) && $recovered['schema'] === 'np-publication-result-v1' &&
    read_work($site, $posts['rollback'])['public_source']['current'], 'original_committed_publication_recovers');
$before = $publication_state();
verify(save_work($rejected_publish) === $recovered && $publication_state() === $before,
    'publication_recovery_does_not_repeat_core_write');
$checks['disconnect_and_unknown_commit_recover_only_original_exact_publication'] = true;

$request = $publish_for($post_id, 'publication-late-native');
$after_commit = false;
$changed = false;
$late = static function ($query) use (&$after_commit, &$changed, $original, $post_id) {
    if ($query === 'COMMIT') {
        $after_commit = true;
    } elseif ($after_commit && !$changed && str_starts_with($query, 'SELECT * FROM ' . \NotePress\Storage\table())) {
        $changed = true;
        verify($original->update($original->posts, ['post_content' => 'TESTONLY skipped-plugin late native body'],
            ['ID' => $post_id]) === 1, 'actual_late_native_fixture_change');
        clean_post_cache($post_id);
    }
    return $query;
};
add_filter('query', $late);
try {
    $late_result = save_work($request);
} finally {
    remove_filter('query', $late);
}
verify($changed && is_wp_error($late_result) && $late_result->get_error_code() === 'notepress_publication_current_changed' &&
    $late_result->get_error_data()['outcome'] === 'committed', 'known_publication_is_not_current_after_late_native_change');
$historical = read_operation($site, $post_id, $request['operation_id'], request_hash($request));
$current = read_work($site, $post_id);
verify(!is_wp_error($historical) && !$current['public_source']['current'] && $current['comparison'] === 'changed' &&
    $current['public_source']['operation'] === $historical, 'late_change_retains_exact_historical_source');
$release = $publish_for($post_id, 'pub-release');
$release['action'] = 'release-work';
verify(!is_wp_error(save_work($release)), 'release_after_native_divergence_preserves_source');
$readopt = $adopt_for($post_id, 'pub-readopt');
$readopt['expected_epoch'] = 2;
$readopt['expected_revision'] = $historical['revision'];
verify(!is_wp_error(save_work($readopt)), 'explicit_new_epoch_retains_prior_publication');
$current = read_work($site, $post_id);
verify($current['authority']['writer_epoch'] === 3 && !$current['public_source']['current'] &&
    $current['public_source']['operation'] === $historical &&
    read_operation($site, $post_id, $publish['operation_id'], request_hash($publish)) === $published,
    'new_epoch_does_not_advance_or_erase_public_source');
$checks['late_native_change_and_release_readoption_keep_history_without_requalification'] = true;

$concurrent_adopt = $adopt_for($posts['concurrent'], 'publication-parallel-adopt');
verify(!is_wp_error(save_work($concurrent_adopt)), 'parallel_fixture_adopted');
$parallel_publish = $publish_for($posts['concurrent'], 'publication-parallel');
$stale_save = $concurrent_adopt;
$stale_save['action'] = 'save-work';
$stale_save['operation_id'] = $run . '-publication-stale-save';
$stale_save['expected_epoch'] = 1;
$stale_save['expected_revision'] = 1;
$children = [];
foreach ([[$parallel_publish, true], [$stale_save, false]] as [$job, $hold]) {
    $process = proc_open([PHP_BINARY, __DIR__ . '/paired-work.php', 'worker'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    verify(is_resource($process), 'publication_parallel_worker_started');
    fwrite($pipes[0], wp_json_encode(['run' => $run, 'request' => $job, 'hold' => $hold]));
    fclose($pipes[0]);
    stream_set_timeout($pipes[1], 15);
    if ($hold) {
        verify(trim(fgets($pipes[1])) === 'READY', 'publication_holds_lock_after_native_update');
    }
    $children[] = [$process, $pipes];
}
$results = [];
foreach ($children as [$process, $pipes]) {
    $output = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    verify(proc_close($process) === 0 && $stderr === '', 'publication_parallel_clean_exit');
    $results[] = json_decode($output, true, 32, JSON_THROW_ON_ERROR);
}
verify($results[1]['started'] < $results[0]['finished'] && $results[0]['started'] < $results[1]['finished'] &&
    ($results[0]['result']['schema'] ?? null) === 'np-publication-result-v1' &&
    ($results[1]['result']['error'] ?? null) === 'notepress_internal_revision_conflict' &&
    read_work($site, $posts['concurrent'])['public_source']['current'] &&
    (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . tables()['versions'] . ' WHERE post_id=' . $posts['concurrent']) === 2,
    'controlled_publication_serializes_against_stale_save_without_duplicate_effect');
$checks['real_controlled_publication_and_save_serialize_on_existing_parent_lock'] = true;

wp_set_current_user($actors['other']);
try {
    verify($wpdb->update($wpdb->posts, ['post_date' => '2090-01-01 00:00:00',
        'post_date_gmt' => '2090-01-01 00:00:00'], ['ID' => $posts['foreign']]) === 1,
        'new_foreign_fixture_future_date');
    clean_post_cache($posts['foreign']);
    $foreign_native = \NotePress\Snapshot\read_native_state($site, $posts['foreign']);
    $foreign_content = ['markdown' => 'TESTONLY plain future work', 'title' => 'TESTONLY future intent',
        'excerpt' => '', 'terms' => ['category' => array_values(array_map(static fn($term) => $term->term_id,
            array_filter($foreign_native['snapshot']->terms, static fn($term) => $term->taxonomy === 'category'))),
            'post_tag' => []]];
    $foreign_adopt = ['schema' => 'np-work-request-v1', 'action' => 'adopt-work', 'site' => $site,
        'actor' => $actors['other'], 'post' => $posts['foreign'], 'operation_id' => $run . '-foreign-adopt',
        'expected_epoch' => 0, 'expected_revision' => 0, 'base' => $foreign_native['fingerprint'],
        'content' => $foreign_content,
        'expected_content_digest' => \NotePress\Content\prepare($site, $posts['foreign'], $foreign_content)['content_digest']];
    verify(!is_wp_error(save_work($foreign_adopt)), 'foreign_plain_work_adopted');
    $foreign_publish = $publish_for($posts['foreign'], 'foreign-publish');
    $before = $publication_state();
    $foreign_user = new \WP_User($actors['other']);
    $foreign_user->set_role('contributor');
    wp_set_current_user(0);
    wp_set_current_user($actors['other']);
    refusal(save_work($foreign_publish), 'publication_forbidden', 403);
    verify($publication_state() === $before, 'missing_publish_permission_has_no_effects');
    $foreign_user->set_role('author');
    wp_set_current_user(0);
    wp_set_current_user($actors['other']);
    verify(is_wp_error(save_work($foreign_publish)) && $publication_state() === $before &&
        get_post($posts['foreign'])->post_status === 'draft',
        'core_future_status_and_cron_conversion_cannot_change_publish_intent');
} finally {
    (new \WP_User($actors['other']))->set_role('author');
    wp_set_current_user($actors['owner']);
}
$checks['current_publish_permission_and_core_future_conversion_refuse_without_effects'] = true;

echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
    'wordpress' => $wp_version, 'php' => PHP_VERSION, 'actor' => $actors['owner'], 'actors' => $actors,
    'posts' => $posts, 'images' => $images, 'term' => $term_id, 'original' => $published, 'checks' => $checks,
    'limits' => 'Internal same-ID synthetic publication only; no external publish route, author UI/preview, HTTPS/nonce or lifecycle acceptance.']) . "\n";
