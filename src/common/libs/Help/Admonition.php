<?php
/**
 * Docusaurus-style admonitions in the help pages: a block that starts with ":::note" (or tip, info, caution, warning,
 * danger), optionally followed by a title (":::note Permissions Required" or ":::note[Permissions Required]"), and
 * ends with a line of ":::". What's inside is ordinary Markdown.
 */

namespace Help;

use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Extension\ExtensionInterface;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\Block\AbstractBlockContinueParser;
use League\CommonMark\Parser\Block\BlockContinue;
use League\CommonMark\Parser\Block\BlockContinueParserInterface;
use League\CommonMark\Parser\Block\BlockStart;
use League\CommonMark\Parser\Block\BlockStartParserInterface;
use League\CommonMark\Parser\Cursor;
use League\CommonMark\Parser\MarkdownParserStateInterface;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;

final class Admonition extends AbstractBlock
{
    // The kinds Docusaurus has, and the AdminLTE callout each is drawn as
    public const KINDS = [
        "note" => ["Note", "info"],
        "info" => ["Info", "info"],
        "tip" => ["Tip", "success"],
        "caution" => ["Caution", "warning"],
        "warning" => ["Warning", "danger"],
        "danger" => ["Danger", "danger"],
    ];

    public function __construct(public string $kind, public string $title)
    {
        parent::__construct();
    }
}

final class AdmonitionParser extends AbstractBlockContinueParser
{
    private Admonition $block;

    public function __construct(string $kind, string $title)
    {
        $this->block = new Admonition($kind, $title);
    }

    public function getBlock(): Admonition
    {
        return $this->block;
    }

    public function isContainer(): bool
    {
        return true;
    }

    public function canContain(AbstractBlock $childBlock): bool
    {
        return true;
    }

    public function tryContinue(Cursor $cursor, BlockContinueParserInterface $activeBlockParser): ?BlockContinue
    {
        if (trim($cursor->getRemainder()) === ":::") return BlockContinue::finished();
        return BlockContinue::at($cursor);
    }
}

final class AdmonitionStartParser implements BlockStartParserInterface
{
    public function tryStart(Cursor $cursor, MarkdownParserStateInterface $parserState): ?BlockStart
    {
        if ($cursor->isIndented()) return BlockStart::none();
        if (!preg_match('/^:::([a-z]+)(?:\[(.*)\]|[ \t]+(.*))?[ \t]*$/', $cursor->getRemainder(), $match)) return BlockStart::none();
        if (!isset(Admonition::KINDS[$match[1]])) return BlockStart::none();
        $title = trim(($match[2] ?? "") !== "" ? $match[2] : ($match[3] ?? ""));
        $cursor->advanceToEnd();
        return BlockStart::of(new AdmonitionParser($match[1], $title))->at($cursor);
    }
}

final class AdmonitionRenderer implements NodeRendererInterface
{
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): HtmlElement
    {
        Admonition::assertInstanceOf($node);
        [$defaultTitle, $colour] = Admonition::KINDS[$node->kind];
        $title = new HtmlElement("p", ["class" => "help-admonition-title"], new HtmlElement("strong", [], htmlspecialchars($node->title !== "" ? $node->title : $defaultTitle)));
        return new HtmlElement("div", ["class" => "callout callout-" . $colour . " help-admonition help-admonition-" . $node->kind], [$title, $childRenderer->renderNodes($node->children())]);
    }
}

final class AdmonitionExtension implements ExtensionInterface
{
    public function register(EnvironmentBuilderInterface $environment): void
    {
        $environment->addBlockStartParser(new AdmonitionStartParser(), 80);
        $environment->addRenderer(Admonition::class, new AdmonitionRenderer());
    }
}
