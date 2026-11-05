<?php
declare(strict_types=1);

namespace NotePress\Tests\PairedWork;

use function NotePress\PairedWork\{save_work, read_work, request_hash, tables, media_owners, media_protected};

if (($argv[1] ?? '') === 'media-reentry') {
    $foreign_post = $posts['foreign'];
    $foreign_image = $images['work'];
    verify($wpdb->update($wpdb->posts, ['post_author' => $actors['other'], 'post_parent' => $foreign_post],
        ['ID' => $foreign_image]) === 1, 'own_new_image_belongs_to_foreign_draft');
    clean_post_cache($foreign_image);
    wp_set_current_user($actors['other']);
    $native = \NotePress\Snapshot\read_native_state($site, $foreign_post);
    $content = ['markdown' => 'TESTONLY foreign draft ![image](notepress-media:' . $foreign_image . ')',
        'title' => 'TESTONLY foreign private image', 'excerpt' => '',
        'terms' => ['category' => [], 'post_tag' => []]];
    $prepared = \NotePress\Content\prepare($site, $foreign_post, $content);
    verify(!is_wp_error($native) && !is_wp_error($prepared), 'foreign_author_reads_own_actual_image');
    $request = ['schema' => 'np-work-request-v1', 'action' => 'adopt-work', 'site' => $site,
        'actor' => $actors['other'], 'post' => $foreign_post, 'operation_id' => $run . '-foreign-image',
        'expected_epoch' => 0, 'expected_revision' => 0, 'base' => $native['fingerprint'],
        'expected_content_digest' => $prepared['content_digest'], 'content' => $content];
    verify(!is_wp_error(save_work($request)), 'foreign_complete_work_with_real_draft_attachment');
    $scans = 0;
    $boundary = static function ($query) use ($foreign_post, &$scans) {
        if (str_starts_with($query, "SELECT post_id FROM " . tables()['articles'] . " WHERE state<>'released'")) {
            if (++$scans > 4) {
                throw new \RuntimeException('TESTONLY bounded recursive scan');
            }
            return str_replace(
                ["WHERE state<>'released'", "WHERE meta_key='_notepress_owner'"],
                ["WHERE state<>'released' AND post_id=$foreign_post",
                    "WHERE meta_key='_notepress_owner' AND post_id=$foreign_post"], $query
            );
        }
        return $query;
    };
    add_filter('query', $boundary);
    try {
        wp_set_current_user($actors['owner']);
        $before = $state();
        $denied = \NotePress\Guards\protected_post($images['public']);
        verify($state() === $before, 'foreign_permission_observation_has_no_writes');
        verify($denied && $scans === 1, 'single_scan_permission_reentry run=' . $run . ';scans=' . $scans);
        wp_set_current_user($actors['other']);
        verify(!media_protected($images['public']), 'scan_recovers_and_healthy_author_keeps_unrelated_permission');
        wp_set_current_user($actors['owner']);
        refusal(read_work($site, $foreign_post), 'binding_forbidden', 403);
        verify($state() === $before, 'permission_reentry_never_exposes_or_changes_foreign_work');
    } finally {
        remove_filter('query', $boundary);
        wp_set_current_user($actors['owner']);
    }
    echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
        'actor' => $actors['owner'], 'actors' => $actors, 'posts' => $posts, 'images' => $images,
        'checks' => ['foreign_draft_image_permission_reentry_refuses_and_scan_recovers' => true],
        'limits' => 'Focused real permission fallback with fixture-scoped enumeration; no full-site healthy proof or external writer.']) . "\n";
    return;
}

$checks = [];
$adopt = $request_for($post_id, 'media-adopt');
$original = save_work($adopt);
verify(!is_wp_error($original), 'media_complete_adoption');
$before = $state();
verify(\NotePress\Guards\protected_post($images['unrelated']), 'actual_full_site_incomplete_refuses_negative');
verify(!current_user_can('edit_post', $images['public']) &&
    wp_delete_attachment($images['work'], true) === false && $state() === $before,
    'actual_full_site_refusal_has_no_attachment_or_work_effects');
$checks['actual_full_site_incomplete_universe_refuses_without_effects'] = true;

$scope_ids = [$post_id, $posts['foreign']];
$enumerations = 0;
$scope = static function ($query) use ($scope_ids, &$enumerations) {
    if (str_starts_with($query, "SELECT post_id FROM " . tables()['articles'] . " WHERE state<>'released'")) {
        $enumerations++;
        $selected = implode(',', $scope_ids);
        return str_replace(
            ["WHERE state<>'released'", "WHERE meta_key='_notepress_owner'"],
            ["WHERE state<>'released' AND post_id IN ($selected)",
                "WHERE meta_key='_notepress_owner' AND post_id IN ($selected)"],
            $query
        );
    }
    return $query;
};
add_filter('query', $scope);
try {
    verify(media_owners() === [$post_id], 'controlled_fixture_enumeration_only');
    verify(media_protected($images['public']) && media_protected($images['work']) &&
        !media_protected($images['unrelated']), 'complete_public_work_union_and_unrelated');
    $before = $state();
    foreach (['public', 'work'] as $label) {
        verify(!current_user_can('edit_post', $images[$label]) &&
            !current_user_can('delete_post', $images[$label]), 'referenced_attachment_capabilities_' . $label);
        verify(wp_delete_attachment($images[$label], true) === false, 'referenced_core_file_delete_refuses_' . $label);
        verify(is_wp_error(wp_update_post(['ID' => $images[$label], 'post_title' => 'TESTONLY rejected'], true)),
            'referenced_core_post_update_refuses_' . $label);
        verify(apply_filters('pre_trash_post', null, get_post($images[$label])) === false &&
            apply_filters('pre_untrash_post', null, get_post($images[$label])) === false,
            'referenced_trash_and_restore_preflight_' . $label);
        $request = new \WP_REST_Request('POST', '/wp/v2/media/' . $images[$label]);
        $request->set_param('id', $images[$label]);
        $request->set_param('title', 'TESTONLY rejected REST update');
        verify(rest_do_request($request)->get_status() === 403, 'referenced_actual_rest_controller_refuses_' . $label);
    }
    verify($state() === $before, 'every_referenced_preflight_preserves_version_index_operations_and_files');
    verify(current_user_can('edit_post', $images['unrelated']) &&
        current_user_can('delete_post', $images['unrelated']) &&
        apply_filters('pre_delete_attachment', null, get_post($images['unrelated']), true) === null,
        'unrelated_capabilities_and_delete_preflight_keep_native_semantics');
    $unrelated_title = get_post($images['unrelated'])->post_title;
    verify(wp_update_post(['ID' => $images['unrelated'], 'post_title' => 'TESTONLY allowed native title'], true) ===
        $images['unrelated'] && get_post($images['unrelated'])->post_title === 'TESTONLY allowed native title',
        'unrelated_core_update_actually_succeeds');
    verify(wp_update_post(['ID' => $images['unrelated'], 'post_title' => $unrelated_title], true) ===
        $images['unrelated'], 'restore_only_new_unrelated_fixture_title');
    $checks['fixture_complete_universe_protects_both_roles_and_allows_unrelated_native_update'] = true;

    $article_table = tables()['articles'];
    $version_table = tables()['versions'];
    $reference_table = tables()['references'];
    $marker = $wpdb->get_row("SELECT * FROM {$wpdb->postmeta} WHERE post_id=$post_id AND meta_key='_notepress_owner'", ARRAY_A);
    $article = $wpdb->get_row("SELECT * FROM $article_table WHERE post_id=$post_id", ARRAY_A);
    $stored_version = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM $version_table WHERE actor_id=%d AND operation_id=%s", $actors['owner'], $original['operation_id']
    ), ARRAY_A);
    $reference_rows = $wpdb->get_results("SELECT * FROM $reference_table WHERE post_id=$post_id", ARRAY_A);
    $fault = static function ($name, $mutate, $restore) use ($state, $images) {
        $before = $state();
        try {
            $mutate();
            verify(\NotePress\Guards\protected_post($images['unrelated']), 'incomplete_negative_refuses_' . $name);
        } finally {
            $restore();
        }
        verify($state() === $before && !media_protected($images['unrelated']), 'exact_own_fixture_restore_' . $name);
    };
    $fault('authority_missing',
        static fn() => $wpdb->delete($article_table, ['post_id' => $post_id]),
        static fn() => $wpdb->insert($article_table, $article));
    $fault('marker_missing',
        static fn() => $wpdb->delete($wpdb->postmeta, ['meta_id' => $marker['meta_id']]),
        static fn() => $wpdb->insert($wpdb->postmeta, $marker));
    $duplicate = 0;
    $fault('duplicate_marker',
        static function () use ($wpdb, $marker, &$duplicate) {
            $copy = $marker;
            unset($copy['meta_id']);
            verify($wpdb->insert($wpdb->postmeta, $copy) === 1, 'own_duplicate_marker_injected');
            $duplicate = (int) $wpdb->insert_id;
        },
        static function () use ($wpdb, &$duplicate) {
            return $wpdb->delete($wpdb->postmeta, ['meta_id' => $duplicate]);
        });
    $fault('epoch_mismatch',
        static fn() => $wpdb->update($article_table, ['writer_epoch' => 99], ['post_id' => $post_id]),
        static fn() => $wpdb->update($article_table, ['writer_epoch' => $article['writer_epoch']], ['post_id' => $post_id]));
    $fault('empty_or_historical_index',
        static fn() => $wpdb->query("UPDATE $reference_table SET writer_epoch=0 WHERE post_id=$post_id"),
        static fn() => $wpdb->query("UPDATE $reference_table SET writer_epoch=1 WHERE post_id=$post_id"));
    foreach ($reference_rows as $reference) {
        $fault('missing_role_' . $reference['attachment_id'],
            static fn() => $wpdb->delete($reference_table, ['post_id' => $post_id, 'writer_epoch' => 1,
                'attachment_id' => $reference['attachment_id']]),
            static fn() => $wpdb->insert($reference_table, $reference));
    }
    $fault('corrupt_immutable_version',
        static fn() => $wpdb->update($version_table, ['content_json' => '{'], ['actor_id' => $actors['owner'],
            'operation_id' => $original['operation_id']]),
        static fn() => $wpdb->update($version_table, ['content_json' => $stored_version['content_json']],
            ['actor_id' => $actors['owner'], 'operation_id' => $original['operation_id']]));
    $checks['fixture_missing_duplicate_corrupt_epoch_and_partial_or_historical_indexes_refuse'] = true;

    foreach (['read_error', 'owner_budget'] as $injection) {
        $failed_enumeration = static function ($query) use ($injection, $run) {
            if (!str_starts_with($query, "SELECT post_id FROM " . tables()['articles'] . " WHERE state<>'released'")) {
                return $query;
            }
            return $injection === 'read_error' ? 'SELECT post_id FROM wp_testonly_absent_' . str_replace('-', '_', $run) :
                implode(' UNION ', array_map(static fn($id) => "SELECT $id AS post_id", range(1, 129)));
        };
        $before = $state();
        add_filter('query', $failed_enumeration, 11);
        try {
            verify(\NotePress\Guards\protected_post($images['unrelated']), 'enumeration_failure_refuses_' . $injection);
        } finally {
            remove_filter('query', $failed_enumeration, 11);
        }
        verify($state() === $before && !media_protected($images['unrelated']), 'enumeration_failure_no_effects_' . $injection);
    }
    $paused = false;
    $slow = static function ($query) use ($wpdb, $post_id, &$paused) {
        if (!$paused && $query === "SELECT * FROM {$wpdb->posts} WHERE ID=$post_id") {
            $paused = true;
            usleep(3100000);
        }
        return $query;
    };
    $before = $state();
    add_filter('query', $slow);
    try {
        verify(\NotePress\Guards\protected_post($images['unrelated']) && $paused, 'elapsed_budget_refuses_after_slow_observation');
    } finally {
        remove_filter('query', $slow);
    }
    verify($state() === $before && !media_protected($images['unrelated']), 'elapsed_budget_does_not_change_state');
    $enumerated = 0;
    $changing = static function ($query) use ($wpdb, $article_table, $post_id, &$enumerated) {
        if (str_starts_with($query, "SELECT post_id FROM $article_table WHERE state<>'released'") && ++$enumerated === 2) {
            $wpdb->update($article_table, ['revision' => 99], ['post_id' => $post_id]);
        }
        return $query;
    };
    add_filter('query', $changing, 11);
    try {
        verify(\NotePress\Guards\protected_post($images['unrelated']), 'authority_change_during_scan_refuses');
    } finally {
        remove_filter('query', $changing, 11);
        $wpdb->update($article_table, ['revision' => $article['revision']], ['post_id' => $post_id]);
    }
    verify($state() === $before && !media_protected($images['unrelated']), 'authority_change_injection_restored');
    $checks['fixture_query_errors_owner_and_elapsed_budgets_and_midscan_changes_refuse'] = true;

    $fault('late_native_content',
        static fn() => $wpdb->update($wpdb->posts, ['post_content' => 'TESTONLY late native change'], ['ID' => $post_id]),
        static fn() => $wpdb->update($wpdb->posts, ['post_content' => $public_html], ['ID' => $post_id]));
    $work_bytes = file_get_contents($paths[1]);
    $fault('work_only_image_bytes',
        static fn() => file_put_contents($paths[1], $work_bytes . "\0"),
        static fn() => file_put_contents($paths[1], $work_bytes));
    $public_bytes = file_get_contents($paths[0]);
    $fault('public_image_bytes',
        static fn() => file_put_contents($paths[0], $public_bytes . "\0"),
        static fn() => file_put_contents($paths[0], $public_bytes));
    verify(read_work($site, $post_id)['work']['operation_id'] === $original['operation_id'],
        'stale_observations_did_not_rebase_or_replace_work');
    $checks['fixture_native_and_public_or_work_media_drift_invalidates_negative_observation'] = true;

    wp_set_current_user($actors['other']);
    $foreign_native = \NotePress\Snapshot\read_native_state($site, $posts['foreign']);
    verify(!is_wp_error($foreign_native), 'foreign_author_native_observation');
    $foreign_content = ['markdown' => 'TESTONLY other author complete work', 'title' => 'TESTONLY other author',
        'excerpt' => '', 'terms' => ['category' => [], 'post_tag' => []]];
    $prepared = \NotePress\Content\prepare($site, $posts['foreign'], $foreign_content);
    verify(!is_wp_error($prepared), 'foreign_author_prepared_work');
    $foreign_request = ['schema' => 'np-work-request-v1', 'action' => 'adopt-work', 'site' => $site,
        'actor' => $actors['other'], 'post' => $posts['foreign'], 'operation_id' => $run . '-foreign-adopt',
        'expected_epoch' => 0, 'expected_revision' => 0, 'base' => $foreign_native['fingerprint'],
        'expected_content_digest' => $prepared['content_digest'], 'content' => $foreign_content];
    verify(!is_wp_error(save_work($foreign_request)), 'foreign_author_actual_adoption');
    wp_set_current_user($actors['owner']);
    verify(media_owners() === [$post_id, $posts['foreign']] && !media_protected($images['unrelated']),
        'healthy_other_actor_not_skipped_or_impersonated');
    refusal(read_work($site, $posts['foreign']), 'binding_forbidden', 403);
    $foreign_article = $wpdb->get_row("SELECT * FROM $article_table WHERE post_id=" . $posts['foreign'], ARRAY_A);
    $fault('other_author_index',
        static fn() => $wpdb->update($article_table, ['reference_hash' => ''], ['post_id' => $posts['foreign']]),
        static fn() => $wpdb->update($article_table, ['reference_hash' => $foreign_article['reference_hash']],
            ['post_id' => $posts['foreign']]));
    $checks['fixture_global_integrity_includes_other_author_without_granting_work_access'] = true;

    $release = $adopt;
    $release['action'] = 'release-work';
    $release['content'] = null;
    $release['expected_epoch'] = 1;
    $release['expected_revision'] = 1;
    $release['operation_id'] = $run . '-media-release';
    verify(!is_wp_error(save_work($release)) && media_owners() === [$posts['foreign']] &&
        !media_protected($images['public']) && !media_protected($images['work']),
        'released_historical_references_do_not_claim_active_use');
    $again = $request_for($post_id, 'media-readopt');
    $again['expected_epoch'] = 2;
    $again['expected_revision'] = 1;
    $readopted = save_work($again);
    verify(!is_wp_error($readopted) && $readopted['writer_epoch'] === 3 &&
        media_protected($images['public']) && media_protected($images['work']),
        'readoption_current_epoch_reestablishes_union_protection');
    $checks['fixture_released_history_and_explicit_new_epoch_keep_distinct_reference_authority'] = true;
} finally {
    remove_filter('query', $scope);
    wp_set_current_user($actors['owner']);
}
verify($enumerations > 0 && \NotePress\Guards\protected_post($images['unrelated']),
    'real_full_site_incomplete_scope_restored');
echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
    'wordpress' => $wp_version, 'php' => PHP_VERSION, 'actor' => $actors['owner'], 'actors' => $actors,
    'posts' => $posts, 'images' => $images, 'term' => $term_id, 'original' => $original, 'checks' => $checks,
    'limits' => 'Real full-site incomplete refusal plus query-scoped healthy fixture branches; not a real full-site healthy negative proof, metadata/file CAS, external writer, HTTPS, nonce or paired UI.']) . "\n";
