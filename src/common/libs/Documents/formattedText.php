<?php
/**
 * The text a business writes for its documents (cover sheet and terms, introductions, footers, purchase order terms),
 * as pdfmake content. It is Markdown - CommonMark with pipe tables - read by league/commonmark, with what a printed
 * document needs on top:
 *
 *   ===  on a line of its own starts a new page
 *   ---  on a line of its own is always a rule, never a heading's underline (only # headings are headings)
 *   ____ any run of underscores is a blank to fill in, never bold, italic or a rule
 *   {placeholders} are swapped for their values once the text has been read, so a value can't change the formatting
 *
 * A line break in a paragraph is a line break on the page. HTML, code and pictures aren't Markdown here: they print as
 * typed. Everything ends up as text in a JSON structure, so nothing typed can do more than that.
 */

use League\CommonMark\Environment\Environment;
use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Delimiter\Processor\EmphasisDelimiterProcessor;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Extension\CommonMark\Parser\Block\BlockQuoteStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Block\HeadingParser;
use League\CommonMark\Extension\CommonMark\Parser\Block\ListBlockStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Block\ThematicBreakStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\AutolinkParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\CloseBracketParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\EscapableParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\OpenBracketParser;
use League\CommonMark\Extension\ConfigurableExtensionInterface;
use League\CommonMark\Extension\Table\Table;
use League\CommonMark\Extension\Table\TableCell;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Extension\Table\TableSection;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\Block\BlockStart;
use League\CommonMark\Parser\Block\BlockStartParserInterface;
use League\CommonMark\Parser\Cursor;
use League\CommonMark\Parser\Inline\NewlineParser;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Parser\MarkdownParserStateInterface;
use League\CommonMark\Util\RegexHelper;
use League\Config\ConfigurationBuilderInterface;

/**
 * Headings that start with # (to ######). CommonMark's own parser also takes a line of = or - under a paragraph as a
 * heading, which would turn the text above a rule into one
 */
class DocumentHeadingStartParser implements BlockStartParserInterface
{
  public function tryStart(Cursor $cursor, MarkdownParserStateInterface $parserState): ?BlockStart
  {
    if ($cursor->isIndented() or $cursor->getNextNonSpaceCharacter() !== "#") return BlockStart::none();
    $cursor->advanceToNextNonSpaceOrTab();
    $match = RegexHelper::matchFirst('/^#{1,6}(?:[ \t]+|$)/', $cursor->getRemainder());
    if (!$match) return BlockStart::none();
    $cursor->advanceBy(strlen($match[0]));
    $text = preg_replace('/^[ \t]*#+[ \t]*$/', '', $cursor->getRemainder());
    $text = preg_replace('/(?<![ \t])[ \t]++#++[ \t]*+$/', '', $text);
    $cursor->advanceToEnd();
    return BlockStart::of(new HeadingParser(strlen(trim($match[0])), $text))->at($cursor);
  }
}

class DocumentFormattedText implements ConfigurableExtensionInterface
{
  //Stands in for an underscore in a blank while the text is read, so it can't be taken for emphasis or a rule
  private const BLANK = "\u{E000}";
  //What a link can open
  private const LINKS = '/^(https?:\/\/|mailto:|tel:)/i';
  private const HEADINGS = [1 => 28, 2 => 20, 3 => 15, 4 => 13, 5 => 12, 6 => 11];
  private const LINK_COLOUR = "#1155CC";

  private static ?MarkdownParser $parser = null;
  private array $values;
  private float $width;
  private string $colour;
  //The lines of the part of the text being read, to find how wide a table's columns were drawn
  private array $lines = [];

  public function configureSchema(ConfigurationBuilderInterface $builder): void
  {
    (new CommonMarkCoreExtension())->configureSchema($builder);
  }
  public function register(EnvironmentBuilderInterface $environment): void
  {
    $environment
      ->addBlockStartParser(new BlockQuoteStartParser(), 70)
      ->addBlockStartParser(new DocumentHeadingStartParser(), 60)
      ->addBlockStartParser(new ThematicBreakStartParser(), 20)
      ->addBlockStartParser(new ListBlockStartParser(), 10)
      ->addInlineParser(new NewlineParser(), 200)
      ->addInlineParser(new EscapableParser(), 80)
      ->addInlineParser(new AutolinkParser(), 50)
      ->addInlineParser(new CloseBracketParser(), 30)
      ->addInlineParser(new OpenBracketParser(), 20)
      ->addDelimiterProcessor(new EmphasisDelimiterProcessor("*"))
      ->addDelimiterProcessor(new EmphasisDelimiterProcessor("_"));
  }

  private function __construct(array $values, float $width, string $colour)
  {
    $this->values = $values;
    $this->width = $width;
    $this->colour = $colour;
  }

  /**
   * @param array $values What to print for each {placeholder}
   * @param float $width How wide the text is printed, for its rules
   * @param string $colour The colour of its rules
   * @return array pdfmake content
   */
  public static function nodes($text, array $values = [], $width = 515, string $colour = "#000000"): array
  {
    if (self::$parser === null) {
      $environment = new Environment();
      $environment->addExtension(new self([], 0, ""));
      $environment->addExtension(new TableExtension());
      self::$parser = new MarkdownParser($environment);
    }
    $formatter = new self($values, floatval($width), $colour);
    $nodes = [];
    foreach (self::pages(str_replace("\r", "", (string) $text)) as $number => $lines) {
      if ($number > 0) $nodes[] = ["text" => "", "pageBreak" => "after"];
      $formatter->lines = $lines;
      $blocks = $formatter->blocks(self::$parser->parse(implode("\n", $lines)), 0, true);
      //A heading that ends its page was put there: a title page. It isn't waiting for the text under it
      if (count($blocks) > 0) unset($blocks[count($blocks) - 1]['headlineLevel']);
      array_push($nodes, ...$blocks);
    }
    return $nodes;
  }

  /**
   * The text as the lines of each of its pages, made ready to be read as Markdown
   */
  private static function pages(string $text): array
  {
    $pages = [[]];
    $inList = false; //Whether the last line with anything on it was part of a list
    $last = ""; //The line before this one
    foreach (explode("\n", $text) as $line) {
      $line = rtrim($line);
      if (preg_match('/^={3,}$/', $line)) {
        $pages[] = [];
        $inList = false;
        $last = "";
        continue;
      }
      $page = &$pages[count($pages) - 1];
      //Blanks to fill in
      $line = preg_replace_callback('/_{2,}/', fn($run) => str_repeat(self::BLANK, strlen($run[0])), $line);
      if (preg_match('/^[\s_' . self::BLANK . ']+$/u', $line)) $line = str_replace("_", self::BLANK, $line);
      //"[Client]: the person named above" is text, not the address of a link
      $line = preg_replace('/^(\s{0,3})(\[[^\]]*\]:)/', '$1\\\\$2', $line);
      $isItem = preg_match('/^\s*(?:[-*+]|\d{1,9}[.)])(?:\s|$)/', $line) === 1 and !preg_match('/^(-{3,}|\*{3,})$/', $line);
      if ($line === "") {
        $page[] = $last = "";
        continue;
      }
      if ($isItem) {
        //A list starts wherever its first item is, even straight after a paragraph and whatever its number
        if (!$inList) {
          if ($last !== "") $page[] = "";
          $line = ltrim($line);
        }
        $inList = true;
      } elseif ($inList and preg_match('/^\s/', $line)) {
        //More of the item above
      } else {
        //Text straight after a list is a new paragraph, not more of its last item
        if ($inList and $last !== "") $page[] = "";
        $inList = false;
        $line = ltrim($line);
      }
      $page[] = $last = $line;
    }
    return $pages;
  }

  /** Text as it is printed: with its blanks and its placeholders' values */
  private function printed(string $text): string
  {
    return strtr(str_replace(self::BLANK, "_", $text), $this->values);
  }

  /**
   * The text runs of everything in $node, a paragraph or part of one
   */
  private function runs(Node $node, array $style = []): array
  {
    $runs = [];
    foreach ($node->children() as $child) {
      if ($child instanceof Text) $runs[] = ["text" => $this->printed($child->getLiteral())] + $style;
      elseif ($child instanceof Newline) $runs[] = ["text" => "\n"];
      elseif ($child instanceof Strong) array_push($runs, ...$this->runs($child, $style + ["bold" => true]));
      elseif ($child instanceof Emphasis) array_push($runs, ...$this->runs($child, $style + ["italics" => true]));
      elseif ($child instanceof Link) {
        $url = $this->printed(str_ireplace(["%7B", "%7D"], ["{", "}"], $child->getUrl())); //A placeholder can be all or part of the address
        array_push($runs, ...$this->runs($child, preg_match(self::LINKS, $url) ? $style + ["link" => $url, "decoration" => "underline", "color" => self::LINK_COLOUR] : $style));
      } else array_push($runs, ...$this->runs($child, $style));
    }
    return $runs;
  }

  /**
   * The blocks in $node as pdfmake content
   *
   * @param int $inset How much narrower than the page they are printed
   * @param bool $top Whether these are the blocks of the text itself, not ones inside a list, quote or table
   * @param bool $tight Whether they are in a list with no space between its items
   */
  private function blocks(Node $node, int $inset, bool $top = false, bool $tight = false): array
  {
    $nodes = [];
    $space = $tight ? 0 : 8;
    foreach ($node->children() as $child) {
      if ($child instanceof Paragraph) {
        $nodes[] = ["text" => $this->runs($child)] + ($tight ? [] : ["margin" => [0, 0, 0, 8]]);
      } elseif ($child instanceof Heading) {
        $level = $child->getLevel();
        $heading = ["text" => $this->runs($child), "fontSize" => self::HEADINGS[$level], "bold" => true, "margin" => $level <= 3 ? [0, 6, 0, 8] : [0, 4, 0, 6]];
        //Kept with the text under it (docSetup.pageBreakBefore in pdfSetup.twig); pdfmake can only move one that isn't inside something else
        if ($top) $heading['headlineLevel'] = $level;
        $nodes[] = $heading;
      } elseif ($child instanceof ThematicBreak) {
        $nodes[] = ["canvas" => [["type" => "line", "x1" => 0, "y1" => 4, "x2" => max(20, $this->width - $inset), "y2" => 4, "lineWidth" => 1.5, "lineColor" => $this->colour]], "margin" => [0, 4, 0, 12]];
      } elseif ($child instanceof ListBlock) {
        $data = $child->getListData();
        $items = [];
        foreach ($child->children() as $item) {
          $inside = $this->blocks($item, $inset + 20, false, $child->isTight());
          if (count($inside) == 0) $items[] = ["text" => ""];
          elseif (count($inside) == 1 and isset($inside[0]['text'])) $items[] = $inside[0];
          else $items[] = ["stack" => $inside];
        }
        $list = [$data->type === ListBlock::TYPE_ORDERED ? "ol" : "ul" => $items];
        if ($data->type === ListBlock::TYPE_ORDERED and $data->start !== null and $data->start != 1) $list['start'] = $data->start;
        //The items of a list with space between them each have their own
        $nodes[] = $list + ["margin" => [0, 0, 0, $child->isTight() ? $space : 0]];
      } elseif ($child instanceof BlockQuote) {
        $inside = $this->blocks($child, $inset + 14);
        $nodes[] = ["table" => ["widths" => ["*"], "body" => [[["stack" => $inside, "color" => "#444444", "margin" => [0, 0, 0, -8]]]]], "layout" => "documentQuote", "margin" => [0, 0, 0, max(4, $space)]];
      } elseif ($child instanceof Table) {
        $nodes[] = $this->table($child, $space);
      }
    }
    return $nodes;
  }

  private function table(Table $table, int $space): array
  {
    $body = [];
    $headerRows = 0;
    foreach ($table->children() as $section) {
      if (!($section instanceof TableSection)) continue;
      foreach ($section->children() as $row) {
        $cells = [];
        $empty = true;
        foreach ($row->children() as $cell) {
          if (!($cell instanceof TableCell)) continue;
          $runs = $this->runs($cell);
          $printed = ["text" => $runs];
          if (count($runs) == 0) $printed = ["text" => " ", "preserveLeadingSpaces" => true]; //A cell left empty to write in keeps the height of a line
          else $empty = false;
          if ($cell->getAlign() !== null) $printed['alignment'] = $cell->getAlign();
          if ($section->isHead()) $printed['bold'] = true;
          $cells[] = $printed;
        }
        //A form to fill in needs no headings: its heading row can be left empty, and then isn't printed
        if ($section->isHead() and $empty) continue;
        if ($section->isHead()) $headerRows++;
        $body[] = $cells;
      }
    }
    $columns = count($body[0] ?? []);
    foreach ($body as &$row) $row = array_pad(array_slice($row, 0, $columns), $columns, ["text" => " ", "preserveLeadingSpaces" => true]);
    unset($row);
    return [
      //pdfmake loses pages if told to keep rows with a heading row that isn't there
      "table" => ($headerRows > 0 ? ["headerRows" => $headerRows, "keepWithHeaderRows" => 1] : []) + ["dontBreakRows" => true, "widths" => $this->tableWidths($table, $columns), "body" => $body],
      "layout" => "documentTable", "margin" => [0, 0, 0, max(4, $space)],
    ];
  }

  /**
   * How wide a table's columns are: as they were drawn in the line of dashes under its headings, so |---|------| makes the
   * second twice as wide as the first. They share the width evenly if that line can't be read
   */
  private function tableWidths(Table $table, int $columns): array
  {
    $dashes = trim($this->lines[$table->getStartLine() ?? -1] ?? "");
    $lengths = [];
    if (preg_match('/^\|?[\s:|-]+$/', $dashes)) {
      $lengths = array_map(fn($cell) => strlen(trim($cell)), explode("|", trim($dashes, "|")));
    }
    if (count($lengths) != $columns or min($lengths ?: [0]) < 1) $lengths = array_fill(0, max(1, $columns), 1);
    $total = array_sum($lengths);
    return array_map(fn($length) => round($length / $total * 100, 2) . "%", $lengths);
  }
}
