<?php
/*
CodeColorer plugin unit tests
https://kpumuk.info/projects/wordpress-plugins/codecolorer
*/

require_once 'test_helper.php';

class HighlightTest extends CodeColorerTestCase {
  private $shtag = "<span class=\"xtra ln-xtra\">";
  private $ehtag = "</span>";

  public function testHighlightOneLine() {
    $this->assertMatchesRegexCompat("#hello<br />\n{$this->shtag}world<br />{$this->ehtag}!#", codecolorer_highlight("[cc highlight=\"2\"]hello\nworld\n![/cc]"));
  }

  public function testHighlightTwoLines() {
    $this->assertMatchesRegexCompat("#{$this->shtag}hello<br />{$this->ehtag}{$this->shtag}world<br />{$this->ehtag}!#", codecolorer_highlight("[cc highlight=\"2,1\"]hello\nworld\n![/cc]"));
  }

  public function testHighlightRange() {
    $this->assertMatchesRegexCompat("#{$this->shtag}hello<br />{$this->ehtag}{$this->shtag}world<br />{$this->ehtag}{$this->shtag}!{$this->ehtag}#", codecolorer_highlight("[cc highlight=\"2-3,1\"]hello\nworld\n![/cc]"));
  }

  public function testHighlightWithCodePhpLanguage() {
    $this->assertMatchesRegexCompat("#{$this->shtag}<span class=\"re0\">\\\$a</span> <span class=\"sy0\">=</span> <span class=\"nu0\">10</span><span class=\"sy0\">;</span><br />{$this->ehtag}<span class=\"re0\">\\\$b</span> <span class=\"sy0\">=</span> <span class=\"nu0\">20</span><span class=\"sy0\">;</span>#", codecolorer_highlight("[cc lang=\"php\" highlight=\"1\"]\$a = 10;\n\$b = 20;[/cc]"));
  }

  public function testHighlightWithGeshiTheme() {
    $this->shtag = "<span style=\"display:block;background-color:\\#ffff66\">";
    $this->assertMatchesRegexCompat("#hello<br />\n{$this->shtag}world<br />{$this->ehtag}!#", codecolorer_highlight("[cc theme=\"geshi\" highlight=\"2\"]hello\nworld\n![/cc]"));
  }

  public function testHighlightOverlappingAndOutOfRangeLines() {
    $rendered = codecolorer_highlight("[cc highlight=\"3-4,2-3,9,5-1000000\"]1\n2\n3\n4\n5[/cc]");

    $this->assertSame(4, substr_count($rendered, $this->shtag));
    $this->assertStringContainsCompat("1<br />\n{$this->shtag}2<br />", $rendered);
  }

  public function testHugeHighlightRangeStaysWithinTheBlock() {
    $rendered = codecolorer_highlight("[cc highlight=\"1-9000000\"]x\ny[/cc]");

    $this->assertSame(2, substr_count($rendered, $this->shtag));
  }

  public function testTabSizeIsCapped() {
    $rendered = codecolorer_highlight("[cc tab_size=\"200000\"]a\tb[/cc]");

    $this->assertLessThan(1000, strlen($rendered));
    $this->assertSame(32, CodeColorerOptions::sanitizeTabSize(200000));
  }

  public function testUnknownLanguageFallsBackToText() {
    $rendered = codecolorer_highlight("[cc lang=\"nosuchlang\"]x < y[/cc]");

    $this->assertStringNotContainsCompat('GeSHi Error', $rendered);
    $this->assertStringNotContainsCompat(dirname(__DIR__), $rendered);
    $this->assertStringContainsCompat('x &lt; y', $rendered);
  }
}
