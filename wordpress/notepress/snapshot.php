<?php

namespace NotePress\Snapshot;

defined('ABSPATH') || exit;

final class Failure extends \RuntimeException {}

function fail($code) {
    throw new Failure($code, 422);
}

function text($value) {
    if (!is_string($value) || preg_match('//u', $value) !== 1) {
        fail('snapshot_utf8');
    }
    return str_replace(["\r\n", "\r"], "\n", $value);
}

function canonical($value, $depth = 0) {
    if ($depth > 32) {
        fail('snapshot_depth');
    }
    if ($value === null) {
        return 'null';
    }
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    if (is_int($value)) {
        $value = (string) $value;
    }
    if (is_string($value)) {
        return '"' . preg_replace_callback('/[\x00-\x1f"\\\\]/', static function ($match) {
            return match ($match[0]) {
                '"' => '\\"', '\\' => '\\\\',
                default => sprintf('\\u%04x', ord($match[0])),
            };
        }, text($value)) . '"';
    }
    if (is_array($value) && array_is_list($value)) {
        return '[' . implode(',', array_map(static fn($entry) => canonical($entry, $depth + 1), $value)) . ']';
    }
    if ($value instanceof \stdClass && get_class($value) === 'stdClass') {
        $fields = get_object_vars($value);
        ksort($fields, SORT_STRING);
        $encoded = [];
        foreach ($fields as $key => $entry) {
            $key = (string) $key;
            if (!preg_match('/^[\x20-\x7e]*$/D', $key)) {
                fail('snapshot_key');
            }
            $encoded[] = canonical($key, $depth + 1) . ':' . canonical($entry, $depth + 1);
        }
        return '{' . implode(',', $encoded) . '}';
    }
    fail('snapshot_type');
}

function integer($value, $signed = false) {
    if (is_int($value)) {
        if (!$signed && $value < 0) {
            fail('snapshot_integer');
        }
        return $value;
    }
    if (!is_string($value) || !preg_match($signed ? '/^(?:0|-?[1-9][0-9]*)$/D' : '/^(?:0|[1-9][0-9]*)$/D', $value) ||
        filter_var($value, FILTER_VALIDATE_INT) === false) {
        fail('snapshot_integer');
    }
    return (int) $value;
}

function rows($query) {
    global $wpdb;
    $result = $wpdb->get_results($query, ARRAY_A);
    if ($wpdb->last_error !== '') {
        fail('snapshot_database');
    }
    return $result;
}

function meta($id, $key) {
    global $wpdb;
    $values = rows($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s ORDER BY meta_id LIMIT 2", $id, $key));
    if (count($values) > 1) {
        fail('snapshot_duplicate_meta');
    }
    return (object) ['exists' => count($values) === 1, 'value' => $values ? $values[0]['meta_value'] : null];
}

function owner($id) {
    $record = meta($id, '_notepress_owner');
    if (!$record->exists) {
        return (object) ['managed' => false, 'writer' => null, 'epoch' => 0, 'state' => 'unmanaged', 'schema' => 'np-owner-v1'];
    }
    try {
        $value = json_decode($record->value, false, 16, JSON_THROW_ON_ERROR);
    } catch (\JsonException $failure) {
        fail('snapshot_owner_unavailable');
    }
    $keys = $value instanceof \stdClass ? array_keys(get_object_vars($value)) : [];
    sort($keys, SORT_STRING);
    if ($keys !== ['epoch', 'schema', 'state', 'writer'] || $value->schema !== 'np-owner-v1' || $value->writer !== 'notepress' ||
        !is_int($value->epoch) || $value->epoch < 1 || !in_array($value->state, ['active', 'frozen'], true) ||
        preg_replace('/[ \t\r\n]/', '', $record->value) !== json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) {
        fail('snapshot_owner_unavailable');
    }
    return (object) ['managed' => true, 'writer' => $value->writer, 'epoch' => $value->epoch, 'state' => $value->state, 'schema' => $value->schema];
}

function terms($id) {
    global $wpdb;
    $found = rows($wpdb->prepare(
        "SELECT tt.taxonomy,tt.term_taxonomy_id,t.term_id,t.name,t.slug,tt.description,tt.parent,tr.term_order
        FROM {$wpdb->term_relationships} tr LEFT JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id=tt.term_taxonomy_id
        LEFT JOIN {$wpdb->terms} t ON tt.term_id=t.term_id
        WHERE tr.object_id=%d AND (tt.taxonomy IN ('category','post_tag') OR tt.term_taxonomy_id IS NULL) ORDER BY tt.taxonomy,tt.term_taxonomy_id", $id
    ));
    return array_map(static function ($term) {
        foreach (['term_taxonomy_id', 'term_id', 'parent'] as $key) {
            $term[$key] = integer($term[$key]);
        }
        $term['term_order'] = integer($term['term_order'], true);
        foreach (['taxonomy', 'name', 'slug', 'description'] as $key) {
            $term[$key] = text($term[$key]);
        }
        return (object) $term;
    }, $found);
}

function relative_path($value) {
    if (!is_string($value) || $value === '' || str_contains($value, '\\') || preg_match('/[\x00-\x1f]/', $value) ||
        preg_match('/^[A-Za-z]:/', $value)) {
        fail('snapshot_media_path');
    }
    foreach (explode('/', $value) as $part) {
        if ($part === '' || $part === '.' || $part === '..') {
            fail('snapshot_media_path');
        }
    }
    return text($value);
}

function origin($parts) {
    if (!isset($parts['scheme'], $parts['host']) || !in_array(strtolower($parts['scheme']), ['http', 'https'], true) ||
        isset($parts['user']) || isset($parts['pass'])) {
        fail('snapshot_media_url');
    }
    return strtolower($parts['scheme']) . '://' . strtolower($parts['host']) . ':' .
        ($parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80));
}

function url_relative($url, $uploads) {
    if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
        $home = parse_url(home_url('/'));
        $url = $home['scheme'] . '://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '') . $url;
    }
    $parts = parse_url($url);
    $base = parse_url($uploads['baseurl']);
    if (!$parts || !$base || origin($parts) !== origin($base) || isset($parts['query']) || isset($parts['fragment'])) {
        fail('snapshot_external_or_dynamic_media');
    }
    $path = rawurldecode($parts['path'] ?? '');
    $prefix = rtrim(rawurldecode($base['path'] ?? ''), '/') . '/';
    if (!str_starts_with($path, $prefix)) {
        fail('snapshot_media_url');
    }
    return relative_path(substr($path, strlen($prefix)));
}

function media_url($relative, $uploads) {
    return rtrim($uploads['baseurl'], '/') . '/' . implode('/', array_map('rawurlencode', explode('/', relative_path($relative))));
}

function image_file($relative, $uploads, &$files, &$total) {
    $relative = relative_path($relative);
    if (isset($files[$relative])) {
        return $files[$relative];
    }
    $root = realpath($uploads['basedir']);
    $candidate = $uploads['basedir'] . '/' . $relative;
    clearstatcache(true, $candidate);
    $path = realpath($candidate);
    if (!$root || !$path || !str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) || !is_file($path)) {
        fail('snapshot_media_missing_or_outside');
    }
    $handle = @fopen($path, 'rb');
    if (!$handle) {
        fail('snapshot_media_unreadable');
    }
    try {
        $before = fstat($handle);
        if (!$before || $before['size'] < 1 || $before['size'] > 5 * 1024 * 1024 || $total + $before['size'] > 20 * 1024 * 1024) {
            fail('snapshot_media_budget');
        }
        $bytes = stream_get_contents($handle, 5 * 1024 * 1024 + 1);
        $after = fstat($handle);
        clearstatcache(true, $candidate);
        $current = @stat($candidate);
        foreach (['dev', 'ino', 'size', 'mtime', 'ctime'] as $field) {
            if (!$current || !$after || $before[$field] !== $after[$field] || $after[$field] !== $current[$field]) {
                fail('snapshot_media_unstable');
            }
        }
        if (realpath($candidate) !== $path || $bytes === false || strlen($bytes) !== $before['size']) {
            fail('snapshot_media_unstable');
        }
        $image = @getimagesizefromstring($bytes);
        if (!$image || !in_array($image['mime'], ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif'], true)) {
            fail('snapshot_media_mime');
        }
        $total += strlen($bytes);
        return $files[$relative] = (object) ['url' => media_url($relative, $uploads), 'sha256' => hash('sha256', $bytes),
            'width' => $image[0], 'height' => $image[1], 'mime' => $image['mime']];
    } finally {
        fclose($handle);
    }
}

function attachment($id, $uploads) {
    global $wpdb;
    $found = rows($wpdb->prepare("SELECT ID,post_author,post_status,post_type,post_mime_type,post_title,post_excerpt,post_content FROM {$wpdb->posts} WHERE ID=%d", $id));
    if (count($found) !== 1 || $found[0]['post_type'] !== 'attachment' ||
        !in_array($found[0]['post_status'], ['inherit', 'publish', 'private'], true)) {
        fail('snapshot_attachment');
    }
    clean_post_cache($id);
    if (!current_user_can('read_post', $id)) {
        fail('snapshot_attachment_forbidden');
    }
    $source = meta($id, '_wp_attached_file');
    if (!$source->exists) {
        fail('snapshot_attachment_source');
    }
    $relative = relative_path($source->value);
    $data = meta($id, '_wp_attachment_metadata');
    $metadata = [];
    if ($data->exists) {
        if (strlen($data->value) > 262144) {
            fail('snapshot_attachment_metadata');
        }
        $metadata = @unserialize($data->value, ['allowed_classes' => false]);
        if (!is_array($metadata) || ($metadata['file'] ?? null) !== $relative) {
            fail('snapshot_attachment_metadata');
        }
    }
    if (!is_array($metadata['sizes'] ?? [])) {
        fail('snapshot_attachment_metadata');
    }
    $candidates = [$relative => [null]];
    foreach ($metadata['sizes'] ?? [] as $name => $size) {
        if (!is_array($size) || !isset($size['file'])) {
            fail('snapshot_attachment_metadata');
        }
        $file = relative_path($size['file']);
        if (str_contains($file, '/')) {
            fail('snapshot_attachment_metadata');
        }
        $path = (dirname($relative) === '.' ? '' : dirname($relative) . '/') . $file;
        $candidates[$path][] = $name;
    }
    if (isset($metadata['original_image'])) {
        $file = relative_path($metadata['original_image']);
        if (str_contains($file, '/')) {
            fail('snapshot_attachment_metadata');
        }
        $path = (dirname($relative) === '.' ? '' : dirname($relative) . '/') . $file;
        $candidates[$path][] = media_url($path, $uploads);
    }
    return ['post' => $found[0], 'relative' => $relative, 'metadata' => $metadata, 'candidates' => $candidates,
        'alt' => meta($id, '_wp_attachment_image_alt')];
}

function identify($relative) {
    global $wpdb;
    $ids = rows($wpdb->prepare(
        "SELECT DISTINCT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON p.ID=m.post_id
        WHERE p.post_type='attachment' AND m.meta_key='_wp_attached_file' AND m.meta_value=%s ORDER BY p.ID LIMIT 2", $relative
    ));
    if (count($ids) !== 1) {
        fail('snapshot_attachment_ambiguous');
    }
    return integer($ids[0]['ID']);
}

function srcset($value) {
    $urls = [];
    foreach (explode(',', $value) as $candidate) {
        if (!preg_match('/^\s*(\S+)\s+([1-9][0-9]*w|(?:[1-9][0-9]*(?:\.[0-9]+)?|0\.[0-9]*[1-9][0-9]*)x)\s*$/D', $candidate, $match)) {
            fail('snapshot_srcset');
        }
        $urls[] = $match[1];
    }
    return $urls;
}

function screen_html($html) {
    global $shortcode_tags;
    if ($shortcode_tags && preg_match_all('/' . get_shortcode_regex(array_keys($shortcode_tags)) . '/s', $html, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $match) {
            if ($match[1] !== '[' || $match[6] !== ']') {
                fail('snapshot_dynamic_content');
            }
        }
    }
    $allowed = ['A','ABBR','B','BLOCKQUOTE','BR','CITE','CODE','DD','DEL','DETAILS','DIV','DL','DT','EM','FIGCAPTION','FIGURE',
        'H1','H2','H3','H4','H5','H6','HR','I','IMG','KBD','LI','MARK','OL','P','PICTURE','PRE','S','SAMP','SMALL','SOURCE',
        'SPAN','STRONG','SUB','SUMMARY','SUP','TABLE','TBODY','TD','TFOOT','TH','THEAD','TIME','TR','U','UL','VAR','WBR',
        'MATH','MROW','MI','MN','MO','MFRAC','MSUP','MSUB','MSUBSUP','MUNDEROVER','MTABLE','MTR','MTD'];
    $processor = new \WP_HTML_Tag_Processor($html);
    $resources = [];
    $picture = 0;
    $picture_count = 0;
    $has_image = false;
    while ($processor->next_token()) {
        $type = $processor->get_token_type();
        if ($type === '#comment' && preg_match('/^\s*\/?wp:/', $processor->get_modifiable_text())) {
            fail('snapshot_dynamic_content');
        }
        if (!in_array($type, ['#tag', '#text', '#comment'], true)) {
            fail('snapshot_html_state');
        }
        if ($type !== '#tag') {
            if ($picture && $type === '#text' && trim($processor->get_modifiable_text()) !== '') {
                fail('snapshot_picture_identity');
            }
            continue;
        }
        $tag = $processor->get_tag();
        if (!in_array($tag, $allowed, true)) {
            fail('snapshot_unsupported_resource');
        }
        if ($processor->is_tag_closer()) {
            if ($tag === 'PICTURE') {
                if (!$picture || !$has_image) {
                    fail('snapshot_picture_identity');
                }
                $picture = 0;
                $has_image = false;
            } elseif ($picture || in_array($tag, ['IMG','SOURCE'], true)) {
                fail('snapshot_picture_identity');
            }
            continue;
        }
        if ($tag === 'PICTURE') {
            if ($picture || $processor->has_self_closing_flag()) {
                fail('snapshot_picture_identity');
            }
            $picture = ++$picture_count;
            $has_image = false;
        } elseif ($tag === 'SOURCE') {
            if (!$picture || $has_image) {
                fail('snapshot_picture_identity');
            }
        } elseif ($picture) {
            if ($tag !== 'IMG' || $has_image) {
                fail('snapshot_picture_identity');
            }
            $has_image = true;
        }
        foreach ($processor->get_attribute_names_with_prefix('') ?? [] as $name) {
            if ($name === 'style' || str_starts_with($name, 'on') ||
                in_array($name, ['poster','background','data','codebase','classid','archive','manifest','srcdoc','xlink:href','ping'], true) ||
                ($name === 'href' && $tag !== 'A') ||
                (str_contains($name, 'src') && !(($name === 'src' && $tag === 'IMG') ||
                    ($name === 'srcset' && in_array($tag, ['IMG','SOURCE'], true))))) {
                fail('snapshot_unsupported_resource');
            }
        }
        if (in_array($tag, ['IMG','SOURCE','PICTURE'], true)) {
            $resource = ['tag' => $tag, 'picture' => $picture];
            foreach (['src', 'srcset', 'class'] as $name) {
                $value = $processor->get_attribute($name);
                if ($value !== null && !is_string($value)) {
                    fail('snapshot_html_state');
                }
                $resource[$name] = $value;
            }
            $resources[] = $resource;
        }
    }
    if ($processor->paused_at_incomplete_token() || $picture) {
        fail('snapshot_html_state');
    }
    return $resources;
}

function references($html, $uploads) {
    $expected = screen_html($html);
    $document = new \DOMDocument();
    $previous = libxml_use_internal_errors(true);
    try {
        if (!$document->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>', LIBXML_NONET)) {
            fail('snapshot_html');
        }
        foreach (libxml_get_errors() as $error) {
            if ($error->code !== 801) {
                fail('snapshot_html_state');
            }
        }
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    $actual = [];
    foreach ((new \DOMXPath($document))->query('//img|//source|//picture') as $element) {
        $resource = ['tag' => strtoupper($element->tagName)];
        foreach (['src', 'srcset', 'class'] as $name) {
            $resource[$name] = $element->hasAttribute($name) ? $element->getAttribute($name) : null;
        }
        $actual[] = $resource;
    }
    if ($actual !== array_map(static fn($entry) => array_diff_key($entry, ['picture' => true]), $expected)) {
        fail('snapshot_html_state');
    }
    $references = [];
    $pictures = [];
    $missing_srcset = [];
    $core_can_add_srcset = preg_match('~<img\s[^>]*wp-image-[0-9]+[^>]*>~i', $html) !== 0;
    foreach ($expected as $image) {
        if ($image['tag'] !== 'IMG') {
            continue;
        }
        preg_match_all('/(?:^|\s)wp-image-([1-9][0-9]*)(?=\s|$)/', $image['class'] ?? '', $matches);
        $ids = array_values(array_unique($matches[1]));
        $urls = $image['src'] !== null ? [$image['src']] : [];
        if ($image['srcset'] !== null) {
            $urls = array_merge($urls, srcset($image['srcset']));
        }
        if (count($ids) > 1 || !$urls) {
            fail('snapshot_image_identity');
        }
        $id = $ids ? integer($ids[0]) : identify(url_relative($urls[0], $uploads));
        if ($image['srcset'] === null && $core_can_add_srcset) {
            $missing_srcset[$id] = true;
        }
        foreach ($urls as $url) {
            $references[$id][] = url_relative($url, $uploads);
        }
        if ($image['picture']) {
            $pictures[$image['picture']] = $id;
        }
    }
    foreach ($expected as $source) {
        if ($source['tag'] !== 'SOURCE') {
            continue;
        }
        $id = $pictures[$source['picture']] ?? null;
        if (!$id || $source['srcset'] === null) {
            fail('snapshot_picture_identity');
        }
        foreach (srcset($source['srcset']) as $url) {
            $references[$id][] = url_relative($url, $uploads);
        }
    }
    return ['items' => $references, 'missing_srcset' => $missing_srcset];
}

function media($references, $featured, $uploads, $missing_srcset = []) {
    if ($featured) {
        $references[$featured] ??= [];
    }
    if (count($references) > 32) {
        fail('snapshot_image_count');
    }
    ksort($references, SORT_NUMERIC);
    $files = [];
    $total = 0;
    $result = [];
    foreach ($references as $id => $used) {
        $attachment = attachment($id, $uploads);
        if (isset($missing_srcset[$id]) && !empty($attachment['metadata']['sizes'])) {
            fail('snapshot_dynamic_srcset_unavailable');
        }
        $post = $attachment['post'];
        $source = image_file($attachment['relative'], $uploads, $files, $total);
        if ($source->mime !== $post['post_mime_type']) {
            fail('snapshot_media_mime');
        }
        foreach (['width', 'height'] as $dimension) {
            if (isset($attachment['metadata'][$dimension]) && integer($attachment['metadata'][$dimension]) !== $source->$dimension) {
                fail('snapshot_attachment_dimensions');
            }
        }
        $variants = [];
        foreach (array_unique($used) as $relative) {
            $names = $attachment['candidates'][$relative] ?? [];
            if (count($names) !== 1) {
                fail('snapshot_media_variant_ambiguous');
            }
            $name = $names[0];
            if ($name === null) {
                continue;
            }
            $image = image_file($relative, $uploads, $files, $total);
            if (isset($attachment['metadata']['sizes'][$name])) {
                if (!is_string($name) || !preg_match('/^[A-Za-z0-9_.-]+$/D', $name)) {
                    fail('snapshot_media_variant_name');
                }
                $spec = $attachment['metadata']['sizes'][$name];
                if (integer($spec['width'] ?? null) !== $image->width || integer($spec['height'] ?? null) !== $image->height ||
                    (isset($spec['mime-type']) && $spec['mime-type'] !== $image->mime)) {
                    fail('snapshot_attachment_dimensions');
                }
            }
            if (isset($variants[$name]) && canonical($variants[$name]) !== canonical($image)) {
                fail('snapshot_media_variant_ambiguous');
            }
            $variants[$name] = (object) (['name' => $name] + get_object_vars($image));
        }
        ksort($variants, SORT_STRING);
        $result[] = (object) ['id' => integer($id), 'owner' => integer($post['post_author']), 'status' => text($post['post_status']),
            'mime' => text($post['post_mime_type']), 'title' => text($post['post_title']), 'caption' => text($post['post_excerpt']),
            'description' => text($post['post_content']), 'alt' => $attachment['alt'], 'source' => $source, 'variants' => array_values($variants)];
    }
    return $result;
}

function collect($site, $id) {
    global $wpdb;
    $post = \NotePress\Storage\row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $id));
    \NotePress\Storage\authorize($site, $post);
    return observe($site, $post);
}

function observe($site, $post) {
    $id = integer($post['ID']);
    if (strlen($post['post_content']) > 1024 * 1024) {
        fail('snapshot_html_limit');
    }
    if (meta($id, '_notepress_public_source')->exists) {
        fail('source_version_unavailable');
    }
    $featured = meta($id, '_thumbnail_id');
    $featured_id = $featured->exists ? integer($featured->value) : 0;
    $native = [];
    foreach (['post_type', 'post_status', 'post_title', 'post_content', 'post_content_filtered', 'post_excerpt', 'post_name', 'guid',
        'post_date', 'post_date_gmt', 'post_modified', 'post_modified_gmt', 'comment_status', 'ping_status'] as $key) {
        $native[$key] = text($post[$key]);
    }
    foreach (['ID', 'post_author', 'post_parent', 'menu_order'] as $key) {
        $native[$key] = integer($post[$key], $key === 'menu_order');
    }
    $native['post_password_present'] = false;
    $native['featured_media'] = (object) ['exists' => $featured->exists, 'id' => $featured->exists ? $featured_id : null];
    $native['permalink'] = text(get_permalink(new \WP_Post((object) $post)));
    $uploads = wp_upload_dir(null, false, true);
    if ($uploads['error']) {
        fail('snapshot_uploads_unavailable');
    }
    if (origin(parse_url($uploads['baseurl'])) !== origin(parse_url(home_url('/')))) {
        fail('snapshot_external_or_dynamic_media');
    }
    $references = references($post['post_content'], $uploads);
    return (object) ['domain' => 'notepress-public', 'schema' => 'np-public-v1', 'content_rules' => 'np-content-v1',
        'site' => text($site), 'post_id' => $id, 'owner' => owner($id), 'native' => (object) $native,
        'source' => (object) ['exists' => false, 'markdown' => null, 'content_version' => null],
        'terms' => terms($id), 'media' => media($references['items'], $featured_id, $uploads, $references['missing_srcset'])];
}

function read($site, $post_id) {
    global $wpdb;
    $previous = $wpdb->suppress_errors(true);
    try {
        if (!is_int($post_id) || $post_id < 1 || !is_string($site)) {
            fail('snapshot_binding');
        }
        $first = collect($site, $post_id);
        $bytes = canonical($first);
        $second = collect($site, $post_id);
        if (!hash_equals($bytes, canonical($second))) {
            fail('snapshot_unstable');
        }
        return ['schema' => 'np-public-v1', 'snapshot' => $second, 'fingerprint' => 'np-public-v1:sha256:' . hash('sha256', $bytes)];
    } catch (\Throwable $failure) {
        if ($failure instanceof Failure) {
            return new \WP_Error('notepress_' . $failure->getMessage(), 'Public snapshot: ' . $failure->getMessage(), ['status' => $failure->getCode()]);
        }
        return \NotePress\Storage\error($failure);
    } finally {
        $wpdb->suppress_errors($previous);
    }
}

function native_state($observed) {
    return (object) [
        'domain' => 'notepress-native-state', 'schema' => 'np-native-state-v1',
        'content_rules' => $observed->content_rules, 'site' => $observed->site,
        'post_id' => $observed->post_id, 'native' => $observed->native,
        'terms' => $observed->terms, 'media' => $observed->media,
    ];
}

function read_native_state($site, $post_id) {
    $public = read($site, $post_id);
    if (is_wp_error($public)) {
        return $public;
    }
    $state = native_state($public['snapshot']);
    $bytes = canonical($state);
    return [
        'schema' => 'np-native-state-v1', 'snapshot' => $state,
        'fingerprint' => 'np-native-state-v1:sha256:' . hash('sha256', $bytes),
        'write_authorized' => false,
    ];
}
