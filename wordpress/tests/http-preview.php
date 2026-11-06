<?php

namespace NotePress\Tests\PairedWork;

use function NotePress\HttpPreview\document;
use function NotePress\PairedWork\{save_work, read_work};

$adopt = $request_for($post_id, 'http-preview-adopt');
$adopt['content']['markdown'] .= "\n\n[TESTONLY inert link](https://example.invalid/leave)";
$prepared = \NotePress\Content\prepare($site, $post_id, $adopt['content']);
verify(!is_wp_error($prepared), 'preview_full_content');
$adopt['expected_content_digest'] = $prepared['content_digest'];
$accepted = save_work($adopt);
verify(!is_wp_error($accepted), 'preview_fixture_adoption');
$current = read_work($site, $post_id);
verify(!is_wp_error($current), 'preview_fixture_state');
$binding = ['schema' => 'np-preview-request-v1', 'site' => $site,
    'actor' => $actors['owner'], 'post' => $post_id, 'writer_epoch' => $accepted['writer_epoch'],
    'revision' => $accepted['revision'], 'work_operation' => $accepted['operation_id'],
    'base' => $current['current']['fingerprint'], 'content_digest' => $accepted['content_digest']];
$before = $state();
$issued = \NotePress\Preview\issue($binding);
verify(!is_wp_error($issued), 'preview_fixture_qualification');
$html = document($issued);
verify(str_starts_with($html, '<!doctype html>') && str_contains($html, 'Content-Security-Policy') &&
    str_contains($html, '<math') && str_contains($html, 'TESTONLY inert link') &&
    !str_contains($html, 'https://example.invalid/leave') &&
    str_contains($html, $issued['configuration']['image_urls'][0]) &&
    str_contains($html, 'name="referrer" content="no-referrer"'),
    'derived_document_preserves_body_math_and_only_verified_images_without_navigation');
foreach (['script', 'image', 'source', 'policy'] as $case) {
    $bad = $issued;
    if ($case === 'script') {
        $bad['html'] .= '<script>window.unexpected=true</script>';
    } elseif ($case === 'image') {
        $bad['html'] .= '<img src="https://example.invalid/unverified.png">';
    } elseif ($case === 'source') {
        $bad['configuration']['image_urls'][] = "https://example.invalid/p.png; script-src *";
    } else {
        $bad['configuration']['scripts'] = 'allow';
    }
    $bad['claims']['html_hash'] = hash('sha256', $bad['html']);
    $bad['claims']['configuration_hash'] = hash('sha256', \NotePress\Storage\encode($bad['configuration']));
    $failed = false;
    try {
        document($bad);
    } catch (\Throwable $failure) {
        $failed = $failure instanceof \NotePress\Storage\Failure || $failure instanceof \NotePress\Snapshot\Failure;
    }
    verify($failed, 'display_refuses_' . $case);
}
verify($state() === $before, 'document_qualification_and_rejections_are_read_only');
echo wp_json_encode(['TESTONLY' => true, 'status' => 'passed', 'run' => $run, 'actor' => $actors['owner'],
    'site' => $site, 'posts' => $posts, 'images' => $images, 'binding' => $binding,
    'checks' => ['same_issue_inert_document_preserves_body_math_and_verified_images',
        'display_rejects_active_or_unverified_resources_without_business_writes']]) . "\n";
