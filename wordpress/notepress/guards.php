<?php

namespace NotePress\Guards;

defined('ABSPATH') || exit;

$notepress_guard_edit_context = null;

function ordinary_post($post_id) {
    $post = get_post($post_id);
    return $post && $post->post_type === 'post';
}

function protected_post($post_id) {
    global $wpdb;
    $previous = null;
    try {
        if (get_post_type($post_id) === 'attachment') {
            $previous = $wpdb->suppress_errors(true);
            return \NotePress\PairedWork\media_protected($post_id);
        }
        return ordinary_post($post_id) && \NotePress\Snapshot\owner($post_id)->managed;
    } catch (\Throwable $failure) {
        return true;
    } finally {
        if ($previous !== null) {
            $wpdb->suppress_errors($previous);
        }
    }
}

function can_edit_post($post_id) {
    global $notepress_guard_edit_context;
    if (!is_int($post_id) || $post_id < 1) {
        return false;
    }
    $previous = $notepress_guard_edit_context;
    $notepress_guard_edit_context = ['actor' => get_current_user_id(), 'post' => $post_id];
    try {
        return current_user_can('edit_post', $post_id);
    } finally {
        $notepress_guard_edit_context = $previous;
    }
}

function map_capabilities($caps, $cap, $actor, $args) {
    global $notepress_guard_edit_context;
    if (in_array($cap, ['edit_term', 'delete_term'], true)) {
        $term_id = (int) ($args[0] ?? 0);
        return $term_id > 0 && protected_term($term_id) ? ['do_not_allow'] : $caps;
    }
    if (!in_array($cap, ['edit_post', 'delete_post', 'add_post_meta', 'edit_post_meta', 'delete_post_meta'], true)) {
        return $caps;
    }
    $post_id = (int) ($args[0] ?? 0);
    if ($cap === 'edit_post' && $notepress_guard_edit_context === ['actor' => $actor, 'post' => $post_id]) {
        return $caps;
    }
    return $post_id > 0 && protected_post($post_id) ? ['do_not_allow'] : $caps;
}

function protected_term($term_id) {
    global $wpdb;
    try {
        if (!\NotePress\Snapshot\rows("SELECT 1 FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID=m.post_id
            WHERE m.meta_key='_notepress_owner' AND p.post_type='post' LIMIT 1")) {
            return false;
        }
        $nodes = [];
        $lookup = static function ($id) use ($wpdb, &$nodes) {
            if (isset($nodes[$id])) {
                return $nodes[$id];
            }
            if (count($nodes) >= 128) {
                throw new \RuntimeException('notepress_term_budget');
            }
            $rows = \NotePress\Snapshot\rows($wpdb->prepare(
                "SELECT tt.term_id,tt.term_taxonomy_id,tt.taxonomy,tt.parent,t.term_id AS stored_term
                FROM {$wpdb->term_taxonomy} tt LEFT JOIN {$wpdb->terms} t ON t.term_id=tt.term_id
                WHERE tt.term_id=%d LIMIT 2", $id
            ));
            if (count($rows) !== 1 || $rows[0]['stored_term'] === null) {
                throw new \RuntimeException('notepress_term_unavailable');
            }
            $row = $rows[0];
            foreach (['term_id', 'term_taxonomy_id', 'parent'] as $key) {
                $row[$key] = \NotePress\Snapshot\integer($row[$key]);
            }
            if ($row['term_id'] !== $id || $row['term_taxonomy_id'] < 1) {
                throw new \RuntimeException('notepress_term_unavailable');
            }
            return $nodes[$id] = $row;
        };
        $root = $lookup($term_id);
        if (!in_array($root['taxonomy'], ['category', 'post_tag'], true)) {
            return false;
        }
        if ($root['taxonomy'] === 'category') {
            $ancestors = [];
            $ancestor = $root;
            while (true) {
                if ($ancestor['taxonomy'] !== 'category' || isset($ancestors[$ancestor['term_id']])) {
                    return true;
                }
                $ancestors[$ancestor['term_id']] = true;
                if ($ancestor['parent'] === 0) {
                    break;
                }
                $ancestor = $lookup($ancestor['parent']);
            }
        } elseif ($root['parent'] !== 0) {
            return true;
        }
        $pending = [$term_id];
        $seen = [];
        $taxonomies = [];
        while ($pending) {
            $id = array_shift($pending);
            if (isset($seen[$id])) {
                return true;
            }
            $row = $lookup($id);
            if ($row['taxonomy'] !== $root['taxonomy']) {
                return true;
            }
            $seen[$id] = true;
            $taxonomies[] = $row['term_taxonomy_id'];
            if ($root['taxonomy'] === 'category') {
                $children = \NotePress\Snapshot\rows($wpdb->prepare(
                    "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy='category' AND parent=%d ORDER BY term_id LIMIT 129", $id
                ));
                if (count($seen) + count($pending) + count($children) > 128) {
                    return true;
                }
                foreach ($children as $child) {
                    $pending[] = \NotePress\Snapshot\integer($child['term_id']);
                }
            }
        }
        $ids = implode(',', $taxonomies);
        $posts = \NotePress\Snapshot\rows("SELECT DISTINCT p.ID FROM {$wpdb->term_relationships} tr
            JOIN {$wpdb->posts} p ON p.ID=tr.object_id
            JOIN {$wpdb->postmeta} m ON m.post_id=p.ID AND m.meta_key='_notepress_owner'
            WHERE tr.term_taxonomy_id IN ($ids) AND p.post_type='post' ORDER BY p.ID LIMIT 513");
        if (count($posts) > 512) {
            return true;
        }
        foreach ($posts as $post) {
            if (\NotePress\Snapshot\owner(\NotePress\Snapshot\integer($post['ID']))->managed) {
                return true;
            }
        }
        return false;
    } catch (\Throwable $failure) {
        return true;
    }
}

function reject_bulk_term_delete() {
    global $wpdb, $taxnow;
    if (!in_array($taxnow, ['category', 'post_tag'], true)) {
        return;
    }
    $taxonomy = get_taxonomy($taxnow);
    if (!$taxonomy || !current_user_can($taxonomy->cap->manage_terms) || !current_user_can($taxonomy->cap->delete_terms)) {
        return;
    }
    $blocked = false;
    try {
        if (_get_list_table('WP_Terms_List_Table')->current_action() !== 'bulk-delete') {
            return;
        }
        foreach ((array) ($_REQUEST['delete_tags'] ?? []) as $value) {
            $id = \NotePress\Snapshot\integer($value);
            $rows = \NotePress\Snapshot\rows($wpdb->prepare(
                "SELECT tt.taxonomy FROM {$wpdb->term_taxonomy} tt JOIN {$wpdb->terms} t ON t.term_id=tt.term_id
                WHERE tt.term_id=%d LIMIT 2", $id
            ));
            if ($id < 1 || count($rows) !== 1 || $rows[0]['taxonomy'] !== $taxnow || protected_term($id)) {
                $blocked = true;
                break;
            }
        }
    } catch (\Throwable $failure) {
        $blocked = true;
    }
    if ($blocked) {
        wp_die('NotePress is protecting a selected term or its state cannot be verified. No terms were deleted.', '', ['response' => 403]);
    }
}

function reject_rest_update($prepared, $request) {
    if (is_wp_error($prepared)) {
        return $prepared;
    }
    foreach ([(int) ($request['id'] ?? 0), (int) ($prepared->ID ?? 0)] as $post_id) {
        if ($post_id > 0 && protected_post($post_id)) {
            if (get_post_type($post_id) === 'attachment') {
                return new \WP_Error('notepress_managed_media', 'NotePress cannot safely change this attachment. Check managed article references first.', ['status' => 409]);
            }
            return new \WP_Error('notepress_managed_post', 'NotePress is protecting this article. Native editing is disabled until its ownership is resolved through the NotePress workflow.', ['status' => 409]);
        }
    }
    return $prepared;
}

function reject_post_update($empty, $postarr) {
    $post_id = (int) ($postarr['ID'] ?? 0);
    if ($post_id > 0 && protected_post($post_id)) {
        return \NotePress\Publication\consume_native_update($postarr) ? $empty : true;
    }
    return $empty;
}

function reject_lifecycle($check, $post) {
    return protected_post((int) $post->ID) ? false : $check;
}

function protected_key($key) {
    global $wpdb;
    static $columns = [];
    $table = $wpdb->postmeta;
    if (!isset($columns[$table])) {
        $column = $wpdb->get_row("SHOW FULL COLUMNS FROM $table WHERE Field='meta_key'", ARRAY_A);
        $collation = $column['Collation'] ?? '';
        $charset = explode('_', $collation)[0];
        if ($wpdb->last_error !== '' || !preg_match('/^[a-zA-Z0-9_]+$/D', $collation) ||
            !preg_match('/^[a-zA-Z0-9]+$/D', $charset)) {
            throw new \RuntimeException('notepress_meta_collation_unavailable');
        }
        $columns[$table] = [$charset, $collation];
    }
    [$charset, $collation] = $columns[$table];
    $result = $wpdb->get_var($wpdb->prepare(
        "SELECT CASE CONVERT(%s USING $charset) COLLATE $collation
            WHEN '_notepress_owner' THEN 'owner'
            WHEN '_notepress_public_source' THEN 'source'
            WHEN '_notepress_published_operation' THEN 'source'
            WHEN '_thumbnail_id' THEN 'featured'
            ELSE 'unprotected' END", $key
    ));
    if ($wpdb->last_error !== '' || !in_array($result, ['owner', 'source', 'featured', 'unprotected'], true)) {
        throw new \RuntimeException('notepress_meta_key_unavailable');
    }
    return $result;
}

function blocks_meta($post_id, $key) {
    if (!ordinary_post($post_id)) {
        return false;
    }
    $kind = protected_key($key);
    return in_array($kind, ['owner', 'source'], true) || ($kind === 'featured' && protected_post($post_id));
}

function reject_meta($check, $post_id, $key) {
    try {
        return blocks_meta((int) $post_id, $key) ? false : $check;
    } catch (\Throwable $failure) {
        return false;
    }
}

function reject_meta_delete($check, $post_id, $key, $value, $delete_all) {
    global $wpdb;
    if (!$delete_all) {
        return reject_meta($check, $post_id, $key);
    }
    try {
        if (protected_key($key) === 'unprotected') {
            return $check;
        }
        $query = $wpdb->prepare(
            "SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID=m.post_id
            WHERE p.post_type='post' AND m.meta_key=%s", $key
        );
        $serialized = maybe_serialize($value);
        if ($serialized !== '' && $serialized !== null && $serialized !== false) {
            $query .= $wpdb->prepare(' AND m.meta_value=%s', $serialized);
        }
        $ids = $wpdb->get_col($query);
        if ($wpdb->last_error !== '') {
            return false;
        }
        foreach ($ids as $id) {
            if (blocks_meta((int) $id, $key)) {
                return false;
            }
        }
        return $check;
    } catch (\Throwable $failure) {
        return false;
    }
}

function meta_row($meta_id) {
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT post_id,meta_key FROM {$wpdb->postmeta} WHERE meta_id=%d", $meta_id
    ), ARRAY_A);
    if ($wpdb->last_error !== '') {
        throw new \RuntimeException('notepress_meta_row_unavailable');
    }
    return $row;
}

function reject_meta_update_by_mid($check, $meta_id, $value, $key) {
    try {
        $row = meta_row($meta_id);
        if ($row && (blocks_meta((int) $row['post_id'], $row['meta_key']) ||
            (is_string($key) && blocks_meta((int) $row['post_id'], $key)))) {
            return false;
        }
        return $check;
    } catch (\Throwable $failure) {
        return false;
    }
}

function reject_meta_delete_by_mid($check, $meta_id) {
    try {
        $row = meta_row($meta_id);
        return $row && blocks_meta((int) $row['post_id'], $row['meta_key']) ? false : $check;
    } catch (\Throwable $failure) {
        return false;
    }
}

function register_hooks() {
    add_filter('map_meta_cap', __NAMESPACE__ . '\\map_capabilities', PHP_INT_MAX, 4);
    add_action('load-edit-tags.php', __NAMESPACE__ . '\\reject_bulk_term_delete');
    add_filter('rest_pre_insert_post', __NAMESPACE__ . '\\reject_rest_update', PHP_INT_MAX, 2);
    add_filter('rest_pre_insert_attachment', __NAMESPACE__ . '\\reject_rest_update', PHP_INT_MAX, 2);
    add_filter('wp_insert_post_empty_content', __NAMESPACE__ . '\\reject_post_update', PHP_INT_MAX, 2);
    foreach (['pre_trash_post', 'pre_untrash_post', 'pre_delete_post', 'pre_delete_attachment'] as $hook) {
        add_filter($hook, __NAMESPACE__ . '\\reject_lifecycle', PHP_INT_MAX, 2);
    }
    foreach (['add_post_metadata', 'update_post_metadata'] as $hook) {
        add_filter($hook, __NAMESPACE__ . '\\reject_meta', PHP_INT_MAX, 3);
    }
    add_filter('delete_post_metadata', __NAMESPACE__ . '\\reject_meta_delete', PHP_INT_MAX, 5);
    add_filter('update_post_metadata_by_mid', __NAMESPACE__ . '\\reject_meta_update_by_mid', PHP_INT_MAX, 4);
    add_filter('delete_post_metadata_by_mid', __NAMESPACE__ . '\\reject_meta_delete_by_mid', PHP_INT_MAX, 2);
}
