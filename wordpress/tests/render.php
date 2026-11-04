<?php
declare(strict_types=1);

namespace NotePress\Tests\Render;

if (PHP_SAPI !== 'cli' || getenv('NOTEPRESS_TEST_ONLY') !== '1' || !getenv('WP_ROOT')) {
    throw new \RuntimeException('TESTONLY isolated WordPress CLI required');
}
require rtrim(getenv('WP_ROOT'), '/') . '/wp-load.php';
if (DB_NAME !== 'notepress_test' || !in_array(parse_url(home_url('/'), PHP_URL_HOST), ['127.0.0.1', 'localhost'], true)) {
    throw new \RuntimeException('TESTONLY loopback database required');
}
require_once dirname(__DIR__) . '/notepress/render.php';
if (hash_file('sha256', (new \ReflectionFunction('NotePress\\Render\\render'))->getFileName()) !==
    hash_file('sha256', dirname(__DIR__) . '/notepress/render.php')) {
    throw new \RuntimeException('TESTONLY installed renderer differs');
}

function verify(bool $condition, string $reason): void {
    if (!$condition) {
        throw new \RuntimeException('TESTONLY assertion: ' . $reason);
    }
}

function rendered(string $source): array {
    $result = \NotePress\Render\render($source);
    verify(!is_wp_error($result), is_wp_error($result) ? $result->get_error_code() : 'render_result');
    verify(hash('sha256', $result['html']) === $result['html_sha256'], 'accurate_html_digest');
    verify(hash('sha256', $result['markdown']) === $result['source_sha256'], 'accurate_source_digest');
    return $result;
}

function rejected(string $source, string $code): void {
    $result = \NotePress\Render\render($source);
    verify(is_wp_error($result) && $result->get_error_code() === 'notepress_' . $code, 'reject_' . $code);
    verify(!isset($result->html), 'error_has_no_reusable_success');
}

function rejects_xml(string $xml, string $reason): void {
    try {
        \NotePress\Render\strict_math($xml);
    } catch (\RuntimeException $error) {
        verify(str_starts_with($error->getMessage(), 'notepress_'), $reason);
        return;
    }
    throw new \RuntimeException('TESTONLY accepted XML: ' . $reason);
}

$actor = (int) getenv('NOTEPRESS_TEST_ACTOR');
wp_set_current_user($actor);
verify($actor > 0 && current_user_can('publish_posts') && !current_user_can('manage_options') &&
    !current_user_can('unfiltered_html'), 'ordinary_author_without_admin_or_unfiltered_html');
verify(\NotePress\Render\availability()['available'], 'bundled_dependencies_and_extensions');
$checks = [];
$fixtures = json_decode(file_get_contents(__DIR__ . '/fixtures/render-math.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ($fixtures as $fixture) {
    $paired = rendered($fixture['markdown']);
    verify(count($paired['formulas']) === $fixture['count'], 'paired_' . $fixture['name']);
    if (isset($fixture['contains'])) {
        verify(str_contains($paired['html'], $fixture['contains']), 'paired_literal_' . $fixture['name']);
    }
}
$checks['shared_obsidian_php_grammar_fixtures'] = true;
$http_calls = 0;
$no_http = static function () use (&$http_calls) {
    $http_calls++;
    return new \WP_Error('TESTONLY_no_http');
};
add_filter('pre_http_request', $no_http);

$source = <<<'MD'
# SIMULATED renderer

分式 $\frac{a_1}{b^2}$ 与求和 $\sum_{i=1}^{n} i$。

$$
\begin{bmatrix}a&b\\c&d\end{bmatrix}
$$

| 标题 | 值 |
| --- | --- |
| 普通文字 | $2+2$ |

- **列表**与[安全链接](https://example.invalid/never-fetch)

`$\input{/etc/passwd}$`

```tex
$$
\write18{literal}
$$
```

    $\unknown{x}$

价格 $5 and $10，转义 \$5。<script>alert(1)</script>
MD;
$result = rendered($source);
verify(count($result['formulas']) === 4 && substr_count($result['html'], '<math ') === 4, 'fraction_sum_matrix_arithmetic');
verify(array_column($result['formulas'], 'tex') === ['\frac{a_1}{b^2}', '\sum_{i=1}^{n} i',
    '\begin{bmatrix}a&b\\\\c&d\end{bmatrix}', '2+2'], 'formula_manifest_in_document_order');
verify(str_contains($result['html'], '<table>') && str_contains($result['html'], '<strong>列表</strong>'), 'table_list_and_formatting');
verify(str_contains($result['html'], '<code>$\input{/etc/passwd}$</code>') &&
    str_contains($result['html'], '\write18{literal}') && str_contains($result['html'], '$\unknown{x}$'), 'code_isolation');
verify(str_contains($result['html'], '$5 and $10') && str_contains($result['html'], '$5。'), 'currency_and_escaped_dollars');
verify(str_contains($result['html'], '&lt;script&gt;') && !str_contains($result['html'], '<script>'), 'raw_html_escaped');
verify(!str_contains($result['html'], 'xmlns=') && wp_kses_post($result['html']) === $result['html'], 'native_kses_exact_mathml');
verify(rendered(str_replace("\n", "\r\n", $source))['content_digest'] === $result['content_digest'], 'lf_only_normalization');
verify(rendered($source . "\nChanged")['content_digest'] !== $result['content_digest'], 'content_digest_binds_input');
$checks['commonmark_formulas_code_currency_html_and_digests'] = true;

foreach ([
    '$5', '$5 and $10', '\$2+2\$', '$ x$', '$x $', '$x$2', '$unclosed',
    '$$\nx', '`$x$`', "```\n\$x\$\n```", "    \$x\$",
] as $literal) {
    verify(rendered($literal)['formulas'] === [], 'literal_dollar_or_code');
}
verify(count(rendered("   $$  \nx^2\n   $$\t")['formulas']) === 1, 'three_space_display_delimiter');
verify(count(rendered("    $$\n    x^2\n    $$")['formulas']) === 0, 'four_space_indented_code');
verify(count(rendered('中文$x$，$2+2$。')['formulas']) === 2, 'unicode_cursor_offsets');
verify(rendered("$$\nx^2")['formulas'] === [], 'unpaired_block_is_literal');
$checks['delimiter_boundaries_and_unicode'] = true;

$wide_header = '|' . implode('|', array_fill(0, 101, 'Header')) . '|';
$wide_separator = '|' . implode('|', array_fill(0, 101, '---')) . '|';
rejected($wide_header . "\n" . $wide_separator . "\n" . str_repeat("|row|\n", 102), 'table_budget');
rejected("|a|b|\n|---|---|\n|one|two|discarded|", 'table_extra_cells');
verify(str_contains(rendered("|a|b|\n|---|---|\n|last|")['html'], 'last'), 'sparse_table_preserves_last_row');
$checks['tables_refuse_truncated_rows_and_extra_cells'] = true;

foreach (['\input{x}', '\write18{x}', '\href{https://example.invalid/}{x}', '\newcommand{\np}{x}',
    '\unknown{x}', '\begin{matrix}x\end{matrix}'] as $tex) {
    rejected('$' . $tex . '$', str_contains($tex, 'matrix') ? 'tex_environment' : 'tex_command');
}
rejected('$\frac{a}{$', 'tex_invalid');
rejected('$x%hidden$', 'tex_comment');
$invalid = \NotePress\Render\render('$x$ and $\unknown{x}$');
verify(is_wp_error($invalid) && $invalid->get_error_data()['formula'] === 2, 'formula_error_location');
rejected("![[" . 'private-note]]', 'unsupported_note_embed');
rejected('![image](https://example.invalid/private.png)', 'unsupported_media');
rejected('[bad](javascript:alert%281%29)', 'unsupported_link');
rejected('[bad](https://user:secret@example.invalid/)', 'unsupported_link');
verify(str_contains(rendered('`![[private-note]]`')['html'], '![[private-note]]'), 'code_embed_literal');
$checks['unsafe_commands_invalid_tex_and_unsupported_references'] = true;
rejected("[gallery]", 'snapshot_dynamic_content');
rejected("```dataview\nLIST\n```", 'unsupported_dynamic_content');
rejected("= this.private", 'unsupported_dynamic_content');
$checks['dynamic_sources_and_registered_shortcodes_refused'] = true;

verify(strlen(rendered(str_repeat('x', 262144))['markdown']) === 262144, 'markdown_exact_byte_limit');
rejected(str_repeat('x', 262145), 'markdown_input');
verify(strlen(rendered(str_repeat('&', 209713) . 'xxx')['html']) === 1048576, 'exact_html_byte_limit');
rejected(str_repeat('&', 209713) . 'xxxx', 'html_budget');
rejected("bad\0text", 'markdown_input');
rejected("\xff", 'markdown_input');
verify(count(rendered(implode(' ', array_fill(0, 64, '$x$')))['formulas']) === 64, 'formula_exact_count');
rejected(implode(' ', array_fill(0, 65, '$x$')), 'formula_budget');
\NotePress\Render\tex_budget(str_repeat(' ', 2047) . 'x');
rejected('$' . str_repeat('x', 2049) . '$', 'tex_bytes');
$budget = new \NotePress\Render\MathBudget();
for ($index = 0; $index < 16; $index++) {
    $budget->add(new \NotePress\Render\InlineMath(str_repeat('x', 2048)));
}
verify(count($budget->nodes) === 16, 'exact_total_tex_bytes');
try {
    $budget->add(new \NotePress\Render\InlineMath('x'));
    throw new \LogicException('TESTONLY accepted total TeX byte overflow');
} catch (\RuntimeException $error) {
    verify($error->getMessage() === 'notepress_formula_budget', 'total_tex_byte_limit');
}
\NotePress\Render\tex_budget(str_repeat('{', 32) . 'x' . str_repeat('}', 32));
rejected('$' . str_repeat('{', 33) . 'x' . str_repeat('}', 33) . '$', 'tex_depth');
rejected(str_repeat('> ', 33) . 'x', 'markdown_depth');
verify(!is_wp_error(\NotePress\Render\render(str_repeat('> ', 30) . 'x')), 'supported_markdown_depth');
$checks['input_count_total_and_nesting_budgets'] = true;

$namespace = 'http://www.w3.org/1998/Math/MathML';
$prefix = '<math xmlns="' . $namespace . '">';
$valid = $prefix . '<mi>x</mi></math>';
verify(\NotePress\Render\strict_math($valid) === '<math><mi>x</mi></math>', 'strict_math_valid_and_html5_namespace');
foreach ([
    '<math xmlns="urn:foreign"><mi>x</mi></math>',
    $prefix . '<mi xmlns="urn:foreign">x</mi></math>',
    '<math xmlns="' . $namespace . '" xmlns:x="urn:foreign"><mi>x</mi></math>',
    $prefix . '<mi onclick="evil">x</mi></math>',
    $prefix . '<mi href="https://example.invalid/">x</mi></math>',
    $prefix . '<mo stretchy="url(evil)">x</mo></math>',
    $prefix . '<script>x</script></math>',
    '<!DOCTYPE math [<!ENTITY x SYSTEM "file:///etc/passwd">]>' . $prefix . '&x;</math>',
    $prefix . '<!-- hidden --><mi>x</mi></math>',
    $prefix . '<mi>x</math>',
] as $xml) {
    rejects_xml($xml, 'strict_xml_reject');
}
verify(strlen(\NotePress\Render\strict_math($prefix . str_repeat('<mi>x</mi>', 511) . '</math>')) > 0, 'exact_math_node_limit');
rejects_xml($prefix . str_repeat('<mi>x</mi>', 512) . '</math>', 'math_node_overflow');
verify(strlen(\NotePress\Render\strict_math($prefix . str_repeat('<mrow>', 30) . '<mi>x</mi>' .
    str_repeat('</mrow>', 30) . '</math>')) > 0, 'exact_math_depth_limit');
rejects_xml($prefix . str_repeat('<mrow>', 31) . '<mi>x</mi>' . str_repeat('</mrow>', 31) . '</math>', 'math_depth_overflow');
$padding = 65536 - strlen($prefix . '<mi></mi></math>');
verify(strlen(\NotePress\Render\strict_math($prefix . '<mi>' . str_repeat('x', $padding) . '</mi></math>')) > 0, 'exact_math_byte_limit');
rejects_xml($prefix . '<mi>' . str_repeat('x', $padding + 1) . '</mi></math>', 'math_bytes_overflow');
$checks['strict_mathml_namespaces_attributes_and_exact_budgets'] = true;

$strip_math = static function ($allowed, $context) {
    if ($context === 'post') {
        unset($allowed['math']);
    }
    return $allowed;
};
add_filter('wp_kses_allowed_html', $strip_math, 10, 2);
try {
    rejected('$x$', 'render_filter_loss');
} finally {
    remove_filter('wp_kses_allowed_html', $strip_math, 10);
}
verify(count(rendered('$x$')['formulas']) === 1, 'later_success_after_failure_is_independent');
$checks['filter_loss_refuses_success_without_stale_state'] = true;

$run = 'np-render-' . bin2hex(random_bytes(5));
$uploads = wp_upload_dir();
verify(empty($uploads['error']) && wp_mkdir_p($uploads['basedir'] . '/' . $run), 'new_testonly_media_directory');
$relative = $run . '/synthetic.png';
$bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jE9sAAAAASUVORK5CYII=', true);
verify(file_put_contents($uploads['basedir'] . '/' . $relative, $bytes) === strlen($bytes), 'synthetic_image_written');
$attachment = wp_insert_attachment(['post_title' => 'TESTONLY SIMULATED ' . $run, 'post_author' => $actor,
    'post_status' => 'inherit', 'post_mime_type' => 'image/png'], $uploads['basedir'] . '/' . $relative, 0, true);
verify(!is_wp_error($attachment), 'new_testonly_attachment');
wp_update_attachment_metadata($attachment, ['width' => 1, 'height' => 1, 'file' => $relative, 'sizes' => []]);
$media_source = '![synthetic](notepress-media:' . $attachment . ')';
$image = rendered($media_source);
verify(count($image['media']) === 1 && $image['media'][0]->id === $attachment &&
    $image['media'][0]->source->sha256 === hash('sha256', $bytes) &&
    str_contains($image['html'], htmlspecialchars($image['media'][0]->source->url, ENT_QUOTES, 'UTF-8')), 'canonical_media_validated_and_resolved');
wp_set_current_user(0);
verify(is_wp_error(\NotePress\Render\render($media_source)), 'unauthorized_media_rejected');
wp_set_current_user($actor);
verify($http_calls === 0, 'no_outbound_http');
remove_filter('pre_http_request', $no_http);
$checks['canonical_media_uses_snapshot_permissions_bytes_and_no_network'] = true;

final class ForeignDependencyFixture {}
verify(class_alias(ForeignDependencyFixture::class, 'League\\CommonMark\\NotePressTestConflict'), 'synthetic_class_collision');
verify(\NotePress\Render\availability()['missing'] === ['dependency-conflict'], 'discovery_reports_dependency_conflict');
rejected('$x$', 'render_unavailable');
$checks['foreign_namespace_class_refuses_renderer_without_changing_features'] = true;

echo wp_json_encode(['TESTONLY' => true, 'SIMULATED' => true, 'status' => 'passed', 'run' => $run,
    'wordpress' => $wp_version, 'php' => PHP_VERSION, 'actor' => $actor, 'attachment' => $attachment,
    'checks' => $checks, 'limits' => 'Internal rendering only; synthetic attachment retained. No adoption, save, preview receipt, publish, HTTP authentication or UI.']) . "\n";
