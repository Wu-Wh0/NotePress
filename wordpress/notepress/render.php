<?php
declare(strict_types=1);

namespace NotePress\Render;

defined('ABSPATH') || exit;

function dependencies_clear(): bool {
    $roots = [
        'League\\CommonMark\\' => [__DIR__ . '/vendor/league/commonmark/'],
        'League\\Config\\' => [__DIR__ . '/vendor/league/config/'],
        'Nette\\' => [__DIR__ . '/vendor/nette/schema/', __DIR__ . '/vendor/nette/utils/'],
        'Psr\\EventDispatcher\\' => [__DIR__ . '/vendor/psr/event-dispatcher/'],
        'MediaWiki\\Extension\\Math\\WikiTexVC\\' => [__DIR__ . '/wikitexvc/'],
    ];
    foreach (array_merge(get_declared_classes(), get_declared_interfaces(), get_declared_traits()) as $class) {
        foreach ($roots as $prefix => $directories) {
            if (strncasecmp($class, $prefix, strlen($prefix)) !== 0) {
                continue;
            }
            $file = (new \ReflectionClass($class))->getFileName();
            $accepted = false;
            foreach ($directories as $directory) {
                $root = realpath($directory);
                if ($file && $root && str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
                    $accepted = true;
                }
            }
            if (!$accepted) {
                return false;
            }
        }
    }
    return true;
}

function availability(): array {
    $missing = [];
    foreach (['intl', 'dom', 'mbstring'] as $extension) {
        if (!extension_loaded($extension)) {
            $missing[] = $extension;
        }
    }
    if (!is_file(__DIR__ . '/vendor/autoload.php') || !is_file(__DIR__ . '/wikitexvc/TexVC.php')) {
        $missing[] = 'bundled-dependencies';
    }
    if (!dependencies_clear()) {
        $missing[] = 'dependency-conflict';
    }
    return ['available' => $missing === [], 'missing' => $missing];
}

function load_dependencies(): void {
    if (!availability()['available']) {
        throw new \RuntimeException('notepress_render_unavailable');
    }
    require_once __DIR__ . '/vendor/autoload.php';
    require_once __DIR__ . '/render-math.php';
}

function reject(string $code): never {
    throw new \RuntimeException('notepress_' . $code);
}

function tex_budget(string $tex): void {
    if ($tex === '' || strlen($tex) > 2048) {
        reject('tex_bytes');
    }
    $depth = 0;
    for ($offset = 0, $length = strlen($tex); $offset < $length; $offset++) {
        if ($tex[$offset] === '\\') {
            $offset++;
        } elseif ($tex[$offset] === '%') {
            reject('tex_comment');
        } elseif ($tex[$offset] === '{') {
            if (++$depth > 32) {
                reject('tex_depth');
            }
        } elseif ($tex[$offset] === '}') {
            $depth--;
        }
    }
    if (preg_match_all('/\\\\([a-zA-Z]+|.)/s', $tex, $commands)) {
        foreach ($commands[1] as $command) {
            if (!in_array($command, ['frac', 'sum', 'begin', 'end', '\\', ',', ';', ' ', '{', '}', '_', '%', '#', '&', '$'], true)) {
                reject('tex_command');
            }
        }
    }
    if (preg_match('/\\\\(?:begin|end)\s*\{(?!bmatrix\})/', $tex)) {
        reject('tex_environment');
    }
}

function strict_math(string $xml): string {
    if (strlen($xml) > 65536 || preg_match('/<!|<\?/', $xml)) {
        reject('math_xml_budget');
    }
    $document = new \DOMDocument();
    $previous = libxml_use_internal_errors(true);
    try {
        $loaded = $document->loadXML($xml, LIBXML_NONET);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    $root = $document->documentElement;
    if (!$loaded || $document->doctype || !$root || $root->localName !== 'math') {
        reject('math_xml');
    }
    $tags = ['math', 'mrow', 'mi', 'mn', 'mo', 'mfrac', 'msup', 'msub', 'msubsup', 'munderover', 'mtable', 'mtr', 'mtd'];
    $attributes = [
        'display' => ['inline', 'block'], 'data-mjx-texclass' => ['ORD', 'OPEN', 'CLOSE'],
        'data-mwe-fence' => ['true', 'false'], 'stretchy' => ['true', 'false'],
        'symmetric' => ['true', 'false'], 'movablelimits' => ['true', 'false'],
    ];
    $stack = [[$root, 1]];
    $count = 0;
    $xpath = new \DOMXPath($document);
    while ($stack) {
        [$element, $depth] = array_pop($stack);
        if (++$count > 512 || $depth > 32) {
            reject('math_tree_budget');
        }
        if ($element->namespaceURI !== 'http://www.w3.org/1998/Math/MathML' || $element->prefix ||
            !in_array($element->localName, $tags, true) || ($element !== $root && $element->localName === 'math')) {
            reject('math_element');
        }
        foreach ($element->attributes as $attribute) {
            if ($attribute->prefix || $attribute->namespaceURI || !isset($attributes[$attribute->name]) ||
                !in_array($attribute->value, $attributes[$attribute->name], true) ||
                ($attribute->name === 'display' && $element !== $root)) {
                reject('math_attribute');
            }
        }
        foreach ($xpath->query('namespace::*', $element) as $namespace) {
            if (!(($namespace->localName === 'xmlns' && $namespace->nodeValue === 'http://www.w3.org/1998/Math/MathML') ||
                ($namespace->localName === 'xml' && $namespace->nodeValue === 'http://www.w3.org/XML/1998/namespace'))) {
                reject('math_namespace');
            }
        }
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                $stack[] = [$child, $depth + 1];
            } elseif (!$child instanceof \DOMText) {
                reject('math_node');
            }
        }
    }
    return str_replace(' xmlns="http://www.w3.org/1998/Math/MathML"', '', $document->saveXML($root));
}

function render(string $markdown) {
    $formula = null;
    $started = hrtime(true);
    try {
        if (strlen($markdown) > 262144 || str_contains($markdown, "\0") || !preg_match('//u', $markdown)) {
            reject('markdown_input');
        }
        load_dependencies();
        $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
        $budget = new MathBudget();
        $environment = new \League\CommonMark\Environment\Environment([
            'html_input' => 'escape', 'allow_unsafe_links' => false, 'max_nesting_level' => 34,
            'max_delimiters_per_line' => 262144,
        ]);
        $environment->addExtension(new \League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension());
        $environment->addExtension(new \League\CommonMark\Extension\Table\TableExtension());
        $environment->addBlockStartParser(new DepthGuard(), PHP_INT_MAX);
        $environment->addBlockStartParser(new DollarBlockStart($budget), 45);
        $environment->addBlockStartParser(new SafeTableStart($budget), 1);
        $environment->addInlineParser(new DollarInline($budget), 60);
        $environment->addInlineParser(new NoteEmbedGuard(), 65);
        $environment->addRenderer(InlineMath::class, new MathRenderer());
        $environment->addRenderer(BlockMath::class, new MathRenderer());
        $document = (new \League\CommonMark\Parser\MarkdownParser($environment))->parse($markdown);
        if (!dependencies_clear()) {
            reject('render_dependency_conflict');
        }
        $images = [];
        $references = [];
        $math_nodes = [];
        foreach ($document->iterator() as $node) {
            if ($node->getDepth() > 32) {
                reject('markdown_depth');
            }
            if ($node instanceof InlineMath || ($node instanceof BlockMath && $node->closed)) {
                $math_nodes[] = $node;
            }
            $dynamic_fence = $node instanceof \League\CommonMark\Extension\CommonMark\Node\Block\FencedCode &&
                preg_match('/^(?:dataview(?:js)?|query|tasks)\b/i', $node->getInfo() ?? '');
            $dynamic_inline = $node instanceof \League\CommonMark\Node\Inline\Text &&
                preg_match('/(?:^|\s)=\s*(?:this\.|dv\.|date\(|dur\(|choice\(|link\()/i', $node->getLiteral());
            $dynamic_code = $node instanceof \League\CommonMark\Extension\CommonMark\Node\Inline\Code &&
                preg_match('/^\$?=\s*\S/', trim($node->getLiteral()));
            if ($dynamic_fence || $dynamic_inline || $dynamic_code) {
                reject('unsupported_dynamic_content');
            }
            if ($node instanceof \League\CommonMark\Extension\CommonMark\Node\Inline\Link) {
                $url = $node->getUrl();
                $parts = wp_parse_url($url);
                if (!preg_match('~^(?:https?://|mailto:|#[^\\s]*)~i', $url) ||
                    preg_match('/[\x00-\x20\\\\]/', $url) || $parts === false ||
                    isset($parts['user']) || isset($parts['pass']) ||
                    (preg_match('~^https?://~i', $url) && empty($parts['host']))) {
                    reject('unsupported_link');
                }
            }
            if ($node instanceof \League\CommonMark\Extension\CommonMark\Node\Inline\Image) {
                if (!preg_match('/^notepress-media:([1-9][0-9]{0,9})$/D', $node->getUrl(), $match)) {
                    reject('unsupported_media');
                }
                $references[(int) $match[1]] = [];
                $images[] = [$node, (int) $match[1]];
            }
        }
        $media = [];
        if ($references) {
            $uploads = wp_get_upload_dir();
            if (!empty($uploads['error'])) {
                reject('media_unavailable');
            }
            $media = \NotePress\Snapshot\media($references, 0, $uploads);
            $urls = [];
            foreach ($media as $item) {
                $urls[$item->id] = $item->source->url;
            }
            foreach ($images as [$node, $id]) {
                $node->setUrl($urls[$id]);
            }
        }
        $formulas = [];
        foreach ($math_nodes as $index => $node) {
            if (hrtime(true) - $started > 5_000_000_000) {
                reject('render_timeout');
            }
            $formula = $index + 1;
            $node->html = render_tex($node->tex, $node instanceof BlockMath);
            $formulas[] = ['tex' => $node->tex, 'display' => $node instanceof BlockMath,
                'mathml_sha256' => hash('sha256', $node->html)];
        }
        $formula = null;
        $html = (string) (new \League\CommonMark\Renderer\HtmlRenderer($environment))->renderDocument($document);
        if (strlen($html) > 1048576) {
            reject('html_budget');
        }
        \NotePress\Snapshot\screen_html($html);
        $filtered = wp_kses_post($html);
        if (hrtime(true) - $started > 5_000_000_000) {
            reject('render_timeout');
        }
        if ($filtered !== $html) {
            reject('render_filter_loss');
        }
        if (!dependencies_clear()) {
            reject('render_dependency_conflict');
        }
        $version = 'np-render-v1';
        $manifest = (object) ['version' => $version, 'markdown' => $markdown, 'html' => $filtered,
            'formulas' => array_map(static fn($item) => (object) $item, $formulas), 'media' => $media];
        return ['markdown' => $markdown, 'html' => $filtered, 'formulas' => $formulas, 'media' => $media,
            'render_version' => $version, 'source_sha256' => hash('sha256', $markdown),
            'html_sha256' => hash('sha256', $filtered),
            'content_digest' => 'np-content-v1:sha256:' . hash('sha256', \NotePress\Snapshot\canonical($manifest))];
    } catch (\Throwable $error) {
        $message = $error instanceof \NotePress\Snapshot\Failure ? 'notepress_' . $error->getMessage() : $error->getMessage();
        $code = str_starts_with($message, 'notepress_') &&
            preg_match('/^notepress_[a-z_]+$/D', $message) ? $message : 'notepress_render_failed';
        return new \WP_Error($code, '内容校验未通过，请检查正文、引用或公式。', ['status' => 422, 'formula' => $formula]);
    }
}
