<?php
/*
CodeColorer plugin unit tests
https://kpumuk.info/projects/wordpress-plugins/codecolorer
*/

require_once 'test_helper.php';

class LanguagesTest extends CodeColorerTestCase {
  public function testTextWithoutCode() {
    $this->assertEquals('hello, world', codecolorer_highlight('hello, world'));
  }

  public function testTextWithCodeNoLanguage() {
    $this->assertEquals("\n\n<div class=\"codecolorer-container text default\" style=\"overflow:auto;white-space:nowrap;width:435px;\"><div class=\"text codecolorer\">hello, world</div></div>\n\n", codecolorer_highlight('[cc]hello, world[/cc]'));
  }

  public function testTextWithCodeTextLanguage() {
    $this->assertEquals("\n\n<div class=\"codecolorer-container text default\" style=\"overflow:auto;white-space:nowrap;width:435px;\"><div class=\"text codecolorer\">hello, world</div></div>\n\n", codecolorer_highlight('[cc lang="text"]hello, world[/cc]'));
  }

  public function testTextWithCodePhpLanguage() {
    $this->assertEquals("\n\n<div class=\"codecolorer-container php default\" style=\"overflow:auto;white-space:nowrap;width:435px;\"><div class=\"php codecolorer\"><span class=\"re0\">\$a</span> <span class=\"sy0\">=</span> <span class=\"nu0\">10</span><span class=\"sy0\">;</span></div></div>\n\n", codecolorer_highlight('[cc lang="php"]$a = 10;[/cc]'));
  }

  public function testTextWithShortCodePhpLanguage() {
    $this->assertEquals("\n\n<div class=\"codecolorer-container php default\" style=\"overflow:auto;white-space:nowrap;width:435px;\"><div class=\"php codecolorer\"><span class=\"re0\">\$a</span> <span class=\"sy0\">=</span> <span class=\"nu0\">10</span><span class=\"sy0\">;</span></div></div>\n\n", codecolorer_highlight('[cc_php]$a = 10;[/cc_php]'));
  }

  public function testClosingTagRepeatsTheSuffixInAnyLetterCase() {
    $this->assertEquals(codecolorer_highlight('[cc_php]$a = 10;[/cc_php]'), codecolorer_highlight('[CC_PHP]$a = 10;[/cc_php]'));
  }

  public function testBlockEndsAtTheClosingTagWithItsSuffix() {
    $this->assertEquals('x <code class="codecolorer text default"><span class="text">a[/cc]b</span></code> y', codecolorer_highlight('x [cci]a[/cc]b[/cci] y'));
  }

  public function testClosingTagWithoutTheLanguageClosesATextBlock() {
    $this->assertEquals(codecolorer_highlight('[cc]$a = 10;[/cc] b'), codecolorer_highlight('[cc_php]$a = 10;[/cc] b'));
  }

  public function testSuffixLongerThanTheLimitDoesNotCloseABlock() {
    $suffix = '_' . str_repeat('a', CodeColorer::MAX_SUFFIX_LENGTH - 1);
    $this->assertStringContainsCompat('codecolorer-container', codecolorer_highlight("[cc{$suffix}]x[/cc{$suffix}]"));
    $this->assertEquals("[cc{$suffix}a]x[/cc{$suffix}a]", codecolorer_highlight("[cc{$suffix}a]x[/cc{$suffix}a]"));
  }

  public function testOptionNameMayBeSeparatedFromItsValue() {
    $this->assertEquals(codecolorer_highlight('[cc lang="php"]$a = 10;[/cc]'), codecolorer_highlight("[cc first_line='5' lang\t= \"php\"]\$a = 10;[/cc]"));
  }
}
