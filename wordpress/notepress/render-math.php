<?php
declare(strict_types=1);

namespace NotePress\Render;

defined('ABSPATH') || exit;

use League\CommonMark\Node\Node;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Inline\AbstractInline;
use League\CommonMark\Parser\Cursor;
use League\CommonMark\Parser\InlineParserContext;
use League\CommonMark\Parser\MarkdownParserStateInterface;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\Block\AbstractBlockContinueParser;
use League\CommonMark\Parser\Block\BlockContinue;
use League\CommonMark\Parser\Block\BlockContinueParserInterface;
use League\CommonMark\Parser\Block\BlockContinueParserWithInlinesInterface;
use League\CommonMark\Parser\InlineParserEngineInterface;
use League\CommonMark\Parser\Block\BlockStart;
use League\CommonMark\Parser\Block\BlockStartParserInterface;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use MediaWiki\Extension\Math\WikiTexVC\TexVC;
use MediaWiki\Extension\Math\WikiTexVC\Nodes\TexNode;
use MediaWiki\Extension\Math\WikiTexVC\MMLnodes\MMLbase;
use MediaWiki\Extension\Math\WikiTexVC\MMLnodes\VisitorFactory;

spl_autoload_register(static function (string $class): void {
    $prefix = 'MediaWiki\\Extension\\Math\\WikiTexVC\\';
    if (str_starts_with($class, $prefix)) {
        $path = __DIR__ . '/wikitexvc/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($path)) {
            require $path;
        }
    }
});

final class MathBudget {
    public array $nodes = [];
    public int $table_cells = 0;
    private int $bytes = 0;

    public function add(InlineMath|BlockMath $node): void {
        if (strlen($node->tex) > 2048) {
            reject('tex_bytes');
        }
        $this->bytes += strlen($node->tex);
        if (count($this->nodes) >= 64 || $this->bytes > 32768) {
            reject('formula_budget');
        }
        $this->nodes[] = $node;
    }
}

final class InlineMath extends AbstractInline {
    public string $html = '';

    public function __construct(public string $tex) {
        parent::__construct();
    }
}

final class BlockMath extends AbstractBlock {
    public string $tex = '';
    public string $html = '';
    public bool $closed = false;
}

final class DepthGuard implements BlockStartParserInterface {
    public function tryStart(Cursor $cursor, MarkdownParserStateInterface $state): ?BlockStart {
        if ($state->getLastMatchedBlockParser()->getBlock()->getDepth() >= 32) {
            reject('markdown_depth');
        }
        return BlockStart::none();
    }
}

final class NoteEmbedGuard implements InlineParserInterface {
    public function getMatchDefinition(): InlineParserMatch {
        return InlineParserMatch::string('![[');
    }

    public function parse(InlineParserContext $context): bool {
        reject('unsupported_note_embed');
    }
}

final class DollarInline implements InlineParserInterface {
    public function __construct(private MathBudget $budget) {}

    public function getMatchDefinition(): InlineParserMatch {
        return InlineParserMatch::string('$');
    }

    public function parse(InlineParserContext $context): bool {
        $cursor = $context->getCursor();
        if ($cursor->peek() === null || $cursor->peek() === '$' || preg_match('/^\s$/u', $cursor->peek()) ||
            ($cursor->peek(-1) === '$' && !$context->getContainer()->lastChild() instanceof InlineMath) ||
            !preg_match('/^\$((?:\\\\[^\r\n]|[^$\\\\\r\n])+)\$(?![0-9])/u',
            $cursor->getRemainder(), $match) || preg_match('/^\s|\s$/u', $match[1])) {
            return false;
        }
        $following = substr($cursor->getRemainder(), strlen($match[0]));
        if (str_starts_with($following, '$') && (strlen($following) < 2 ||
            $following[1] === '$' || preg_match('/^\s/u', substr($following, 1)))) {
            return false;
        }
        if ($context->getDelimiterStack()->getLastBracket()) {
            for ($offset = 0, $length = strlen($match[1]); $offset < $length; $offset++) {
                if ($match[1][$offset] === '\\') {
                    $offset++;
                } elseif ($match[1][$offset] === ']' &&
                    closes_link($context, mb_strlen(substr($match[0], 0, $offset + 2), 'UTF-8'))) {
                    return false;
                }
            }
        }
        $node = new InlineMath($match[1]);
        $this->budget->add($node);
        $cursor->advanceBy(mb_strlen($match[0], 'UTF-8'));
        $context->getContainer()->appendChild($node);
        return true;
    }
}

function closes_link(InlineParserContext $context, int $characters): bool {
    $opener = $context->getDelimiterStack()->getLastBracket();
    $cursor = clone $context->getCursor();
    $cursor->advanceBy($characters);
    $after_close = $cursor->saveState();
    $close_position = $cursor->getPosition() - 1;
    if ($cursor->getCurrentCharacter() === '(') {
        $cursor->advanceBy(1);
        $cursor->advanceToNextNonSpaceOrNewline();
        if (\League\CommonMark\Util\LinkParserHelper::parseLinkDestination($cursor) !== null) {
            $before_space = $cursor->getPosition();
            $cursor->advanceToNextNonSpaceOrNewline();
            if ($cursor->getPosition() > $before_space) {
                \League\CommonMark\Util\LinkParserHelper::parseLinkTitle($cursor);
                $cursor->advanceToNextNonSpaceOrNewline();
            }
            if ($cursor->getCurrentCharacter() === ')') {
                return true;
            }
        }
    }
    $cursor->restoreState($after_close);
    $before_label = $cursor->getPosition();
    $length = \League\CommonMark\Util\LinkParserHelper::parseLinkLabel($cursor);
    if ($length > 2) {
        $label = $cursor->getSubstring($before_label + 1, $length - 2);
    } elseif (!$opener->hasNext() && $close_position - $opener->getPosition() <= 999) {
        $label = $cursor->getSubstring($opener->getPosition(), $close_position - $opener->getPosition());
    } else {
        return false;
    }
    return $context->getReferenceMap()->get($label) !== null;
}

final class SafeTableStart implements BlockStartParserInterface {
    public function __construct(private MathBudget $budget) {}

    public function tryStart(Cursor $cursor, MarkdownParserStateInterface $state): ?BlockStart {
        $start = (new \League\CommonMark\Extension\Table\TableStartParser())->tryStart($cursor, $state);
        if ($start === null) {
            return null;
        }
        $lines = explode("\n", $state->getParagraphContent());
        $columns = count(\League\CommonMark\Extension\Table\TableParser::split(end($lines)));
        $parsers = [];
        foreach ($start->getBlockParsers() as $parser) {
            $parsers[] = $parser instanceof \League\CommonMark\Extension\Table\TableParser ?
                new SafeTable($parser, $columns, $this->budget) : $parser;
        }
        return BlockStart::of(...$parsers)->at($cursor)->replaceActiveBlockParser();
    }
}

final class SafeTable extends AbstractBlockContinueParser implements BlockContinueParserWithInlinesInterface {
    private bool $separator = true;

    public function __construct(private \League\CommonMark\Extension\Table\TableParser $parser,
        private int $columns, private MathBudget $budget) {
        $this->count_row();
    }

    private function count_row(): void {
        $this->budget->table_cells += $this->columns;
        if ($this->budget->table_cells > 10000) {
            reject('table_budget');
        }
    }

    public function getBlock(): AbstractBlock {
        return $this->parser->getBlock();
    }

    public function canHaveLazyContinuationLines(): bool {
        return true;
    }

    public function tryContinue(Cursor $cursor, BlockContinueParserInterface $activeBlockParser): ?BlockContinue {
        return $this->parser->tryContinue($cursor, $activeBlockParser);
    }

    public function addLine(string $line): void {
        if ($this->separator) {
            $this->separator = false;
        } else {
            if (count(\League\CommonMark\Extension\Table\TableParser::split($line)) > $this->columns) {
                reject('table_extra_cells');
            }
            $this->count_row();
        }
        $this->parser->addLine($line);
    }

    public function parseInlines(InlineParserEngineInterface $inlineParser): void {
        $this->parser->parseInlines($inlineParser);
    }
}

final class DollarBlock extends AbstractBlockContinueParser {
    private BlockMath $node;
    private bool $opening = true;

    public function __construct(private MathBudget $budget) {
        $this->node = new BlockMath();
    }

    public function getBlock(): AbstractBlock {
        return $this->node;
    }

    public function tryContinue(Cursor $cursor, BlockContinueParserInterface $activeBlockParser): ?BlockContinue {
        if (!$cursor->isIndented() && preg_match('/^ {0,3}\$\$[ \t]*$/D', $cursor->getRemainder())) {
            $this->node->closed = true;
            $cursor->advanceToEnd();
            return BlockContinue::finished();
        }
        return BlockContinue::at($cursor);
    }

    public function addLine(string $line): void {
        if ($this->opening) {
            $this->opening = false;
            return;
        }
        $this->node->tex .= $line . "\n";
    }

    public function closeBlock(): void {
        if ($this->node->closed) {
            $this->node->tex = rtrim($this->node->tex, "\n");
            $this->budget->add($this->node);
        }
    }
}

final class DollarBlockStart implements BlockStartParserInterface {
    public function __construct(private MathBudget $budget) {}

    public function tryStart(Cursor $cursor, MarkdownParserStateInterface $state): ?BlockStart {
        if ($cursor->isIndented() || !preg_match('/^ {0,3}\$\$[ \t]*$/D', $cursor->getRemainder())) {
            return BlockStart::none();
        }
        $cursor->advanceToEnd();
        return BlockStart::of(new DollarBlock($this->budget))->at($cursor);
    }
}

final class MathRenderer implements NodeRendererInterface {
    public function render(Node $node, ChildNodeRendererInterface $children): string {
        if ($node instanceof BlockMath && !$node->closed) {
            return '<p>' . htmlspecialchars("$$\n" . $node->tex, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';
        }
        return $node->html;
    }
}

function render_tex(string $tex, bool $display): string {
    tex_budget($tex);
    $result = (new TexVC())->check($tex);
    if (($result['status'] ?? null) !== '+' || ($result['success'] ?? false) !== true || !empty($result['warnings'])) {
        reject('tex_invalid');
    }
    $stack = [[$result['input'], 1]];
    $count = 0;
    while ($stack) {
        [$node, $depth] = array_pop($stack);
        if (++$count > 512 || $depth > 32) {
            reject('tex_tree_budget');
        }
        if ($node instanceof TexNode) {
            foreach ($node->getArgs() as $child) {
                if ($child instanceof TexNode) {
                    $stack[] = [$child, $depth + 1];
                }
            }
        }
    }
    $tree = $result['input']->toMMLtree();
    $factory = new VisitorFactory();
    $stack = [[$tree, 1]];
    $count = 0;
    while ($stack) {
        [$node, $depth] = array_pop($stack);
        if (!$node instanceof MMLbase || ++$count > 511 || $depth > 31) {
            reject('math_tree_budget');
        }
        $node->setVisitorFactory($factory);
        foreach ($node->getChildren() as $child) {
            if ($child instanceof MMLbase) {
                $stack[] = [$child, $depth + 1];
            }
        }
    }
    return strict_math('<math xmlns="http://www.w3.org/1998/Math/MathML" display="' .
        ($display ? 'block' : 'inline') . '">' . (string) $tree . '</math>');
}
