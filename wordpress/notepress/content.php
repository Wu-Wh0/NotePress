<?php

namespace NotePress\Content;

defined('ABSPATH') || exit;

final class Failure extends \RuntimeException {}

function fail($code, $status = 422) {
    throw new Failure($code, $status);
}

function terms($post_id, $selection) {
    global $wpdb;
    $keys = is_array($selection) ? array_keys($selection) : [];
    sort($keys, SORT_STRING);
    if ($keys !== ['category', 'post_tag']) {
        fail('terms');
    }
    $count = 0;
    $result = [];
    foreach (['category', 'post_tag'] as $taxonomy) {
        $ids = $selection[$taxonomy];
        if (!is_array($ids) || !array_is_list($ids)) {
            fail('terms');
        }
        $count += count($ids);
        if ($count > 128) {
            fail('term_limit', 413);
        }
        $definition = get_taxonomy($taxonomy);
        if (!$definition || !in_array('post', $definition->object_type, true) ||
            !current_user_can($definition->cap->assign_terms)) {
            fail('term_forbidden', 403);
        }
        $seen = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1 || isset($seen[$id])) {
                fail('terms');
            }
            $seen[$id] = true;
            $rows = \NotePress\Snapshot\rows($wpdb->prepare(
                "SELECT tt.taxonomy,tt.term_taxonomy_id,t.term_id,t.name,t.slug,tt.description,tt.parent,
                    COALESCE(tr.term_order,0) AS term_order
                FROM {$wpdb->term_taxonomy} tt JOIN {$wpdb->terms} t ON t.term_id=tt.term_id
                LEFT JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id=tt.term_taxonomy_id AND tr.object_id=%d
                WHERE t.term_id=%d AND tt.taxonomy=%s", $post_id, $id, $taxonomy
            ));
            if (count($rows) !== 1) {
                fail('term_unavailable');
            }
            if (!current_user_can('assign_term', $id)) {
                fail('term_forbidden', 403);
            }
            $term = $rows[0];
            foreach (['term_id', 'term_taxonomy_id', 'parent'] as $field) {
                $term[$field] = \NotePress\Snapshot\integer($term[$field]);
            }
            $term['term_order'] = \NotePress\Snapshot\integer($term['term_order'], true);
            foreach (['taxonomy', 'name', 'slug', 'description'] as $field) {
                $term[$field] = \NotePress\Snapshot\text($term[$field]);
            }
            $result[] = (object) $term;
        }
    }
    usort($result, static fn($first, $second) =>
        strcmp($first->taxonomy, $second->taxonomy) ?: $first->term_taxonomy_id <=> $second->term_taxonomy_id);
    return $result;
}

function prepare($site, $post_id, $value) {
    global $wpdb;
    $previous = $wpdb->suppress_errors(true);
    try {
        $keys = is_array($value) ? array_keys($value) : [];
        sort($keys, SORT_STRING);
        if (!is_string($site) || !is_int($post_id) || $post_id < 1 ||
            $keys !== ['excerpt', 'markdown', 'terms', 'title']) {
            fail('input');
        }
        \NotePress\Storage\authorize($site, \NotePress\Storage\row(
            $wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id)
        ));
        $text = \NotePress\Storage\snapshot([
            'markdown' => $value['markdown'], 'title' => $value['title'], 'excerpt' => $value['excerpt'],
            'media' => [], 'terms' => [],
        ]);
        $terms = terms($post_id, $value['terms']);
        $rendered = \NotePress\Render\render($text['markdown']);
        if (is_wp_error($rendered)) {
            return $rendered;
        }
        $content = (object) [
            'domain' => 'notepress-complete-content', 'schema' => 'np-content-v2',
            'markdown' => $rendered['markdown'], 'title' => $text['title'], 'excerpt' => $text['excerpt'],
            'terms' => $terms, 'html' => $rendered['html'], 'render_version' => $rendered['render_version'],
            'formulas' => array_map(static fn($formula) => (object) $formula, $rendered['formulas']),
            'media' => $rendered['media'],
        ];
        $bytes = \NotePress\Snapshot\canonical($content);
        if (strlen($bytes) > 2097152) {
            fail('manifest_limit', 413);
        }
        return [
            'schema' => 'np-prepared-content-v1', 'site' => $site,
            'actor' => get_current_user_id(), 'post' => $post_id, 'content' => $content,
            'content_digest' => 'np-content-v2:sha256:' . hash('sha256', $bytes),
            'write_authorized' => false,
        ];
    } catch (Failure $failure) {
        return new \WP_Error('notepress_content_' . $failure->getMessage(),
            'Complete content validation failed.', ['status' => $failure->getCode()]);
    } catch (\NotePress\Snapshot\Failure $failure) {
        return new \WP_Error('notepress_' . $failure->getMessage(),
            'Referenced content state is unavailable.', ['status' => $failure->getCode()]);
    } catch (\Throwable $failure) {
        return \NotePress\Storage\error($failure);
    } finally {
        $wpdb->suppress_errors($previous);
    }
}
