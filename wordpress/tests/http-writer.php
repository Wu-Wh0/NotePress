<?php

namespace NotePress\Tests\PairedWork;

use function NotePress\HttpPreview\{prepare_work, write_work};
use function NotePress\PairedWork\request_hash;

$wire = static function ($route, $input, $method = 'POST') use ($post_id) {
    $request = new \WP_REST_Request($method, '/notepress/v1/posts/' . $post_id . '/' . $route);
    $request->set_url_params(['id' => (string) $post_id]);
    $request->set_header('Content-Type', 'application/json');
    $request->set_body(wp_json_encode($input));
    return $request;
};
$original = $request_for($post_id, 'http-adopt');
$native = \NotePress\Snapshot\read_native_state($site, $post_id);
$original['content']['terms']['category'] = array_values(array_map(static fn($term) => $term->term_id,
    array_filter($native['snapshot']->terms, static fn($term) => $term->taxonomy === 'category')));
$original['expected_content_digest'] = \NotePress\Content\prepare($site, $post_id, $original['content'])['content_digest'];
$input = $original;
unset($input['expected_content_digest']);
$input['schema'] = 'np-work-prepare-request-v1';
$before = $state();
$prepared = prepare_work($wire('prepare', $input));
verify(!is_wp_error($prepared) && $prepared['schema'] === 'np-work-preparation-v1' &&
    $prepared['request'] === $original && $prepared['request_hash'] === request_hash($original) &&
    $prepared['write_authorized'] === false && $state() === $before,
    'preparation_keeps_every_intent_field_and_has_no_business_effects');
foreach ([
    ['schema', 'np-work-request-v1', 'http_prepare_invalid', 422],
    ['expected_revision', 1, 'preparation_state_conflict', 409],
    ['base', 'np-native-state-v1:sha256:' . str_repeat('0', 64), 'base_conflict', 409],
    ['action', 'save-work', 'adoption_required', 409],
    ['site', 'np-home-sha256:' . str_repeat('0', 64), 'binding_forbidden', 403],
    ['actor', $actors['other'], 'binding_forbidden', 403],
    ['post', $posts['foreign'], 'binding_forbidden', 403],
] as [$field, $value, $error, $status]) {
    $invalid = $input;
    $invalid[$field] = $value;
    refusal(prepare_work($wire('prepare', $invalid)), $error, $status);
    verify($state() === $before, 'invalid_preparation_preserves_all_fixture_data');
}
$invalid = $input;
$invalid['expected_content_digest'] = $original['expected_content_digest'];
refusal(prepare_work($wire('prepare', $invalid)), 'http_prepare_invalid', 422);
$invalid = $original;
$invalid['action'] = 'publish-work';
$invalid['content'] = null;
refusal(write_work($wire('publish', $invalid)), 'http_action', 422);
refusal(write_work($wire('work', $original, 'PUT')), 'http_action', 422);
verify($state() === $before, 'unqualified_or_wrong_action_callbacks_cannot_write');
echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
    'site' => $site, 'actor' => $actors['owner'], 'posts' => $posts, 'images' => $images,
    'preparation' => $input, 'request' => $original, 'request_hash' => request_hash($original),
    'checks' => ['preparation_preserves_complete_bound_intent_without_writes',
        'preparation_state_binding_and_qualified_only_callback_refusals_preserve_data']]) . "\n";
