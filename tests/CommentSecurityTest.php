<?php
/*
CodeColorer plugin unit tests
https://kpumuk.info/projects/wordpress-plugins/codecolorer
*/

require_once 'test_helper.php';

class CommentSecurityTest extends CodeColorerTestCase {
    private $payload = "[cc class='\\\"><script>window.__codecolorer_poc=\"comment\"</script><div ']function x(){return 1;}[/cc]";
    private $disabledPayload = "[cc no_cc='true']<script>window.__codecolorer_poc=\"disabled\"</script>[/cc]";
    private $widthPayload = "[cc width='1px;\" onmouseover=\"alert(1)']function sized(){return 1;}[/cc]";

    private function runWithUploadDir($callback) {
        $old_upload_basedir = $GLOBALS['wp_upload_basedir'];
        $upload_basedir = sys_get_temp_dir() . '/codecolorer-comment-security-' . uniqid('', true);

        mkdir($upload_basedir, 0777, true);
        $GLOBALS['wp_upload_basedir'] = $upload_basedir;

        try {
            $callback($upload_basedir);
        } finally {
            $this->removeDirectory($upload_basedir);
            $GLOBALS['wp_upload_basedir'] = $old_upload_basedir;
        }
    }

    private function removeDirectory($directory) {
        if (!is_dir($directory)) {
            return;
        }

        $items = scandir($directory);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $directory . '/' . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($directory);
    }

    private function assertNeutralizedScriptPayload($rendered, $code) {
        $this->assertStringNotContainsCompat('<script>', $rendered);
        $this->assertStringNotContainsCompat('codecolorer_poc', $rendered);
        $this->assertStringContainsCompat($code, $rendered);
    }

    private function assertRenderedLiteralHtmlIsPreserved($rendered, $literal_text) {
        $this->assertStringNotContainsCompat('<b>', $rendered);
        $this->assertStringContainsCompat($literal_text, $rendered);
        $this->assertStringContainsCompat('&lt;', $rendered);
        $this->assertStringContainsCompat('&lt;/', $rendered);
    }

  public function testMaliciousClassPayloadIsNotRenderedAsScript() {
    $rendered = codecolorer_highlight($this->payload);

    $this->assertNeutralizedScriptPayload($rendered, 'function x(){return 1;}');
  }

  public function testCommentPipelineDoesNotRenderInjectedScript() {
    $rendered = codecolorer_simulate_comment_render($this->payload);

    $this->assertNeutralizedScriptPayload($rendered, 'function x(){return 1;}');
  }

    public function testDisabledBlockEscapesHtmlFromComments() {
        $rendered = codecolorer_simulate_comment_render($this->disabledPayload);

        $this->assertStringNotContainsCompat('<script>', $rendered);
        $this->assertStringContainsCompat('&lt;script&gt;', $rendered);
        $this->assertStringContainsCompat('window.__codecolorer_poc=&quot;disabled&quot;', $rendered);
    }

    public function testCommentShortCodePhpBlockPreservesLiteralHtml() {
        $payload = '[cc_php]<b>tag</b>[/cc_php]';
        $submitted = codecolorer_simulate_comment_submission($payload);
        $rendered = codecolorer_render_comment($submitted);

        $this->assertSame('[cc_php escaped="true"]&lt;b&gt;tag&lt;/b&gt;[/cc_php]', $submitted);
        $this->assertRenderedLiteralHtmlIsPreserved($rendered, 'tag');
    }

    public function testCommentInlineShortCodePhpBlockPreservesLiteralHtml() {
        $payload = '[cci_php]<b>tag</b>[/cci_php]';
        $submitted = codecolorer_simulate_comment_submission($payload);
        $rendered = codecolorer_render_comment($submitted);

        $this->assertSame('[cci_php escaped="true"]&lt;b&gt;tag&lt;/b&gt;[/cci_php]', $submitted);
        $this->assertRenderedLiteralHtmlIsPreserved($rendered, 'tag');
    }

    public function testCommentPipelineIgnoresFileAttribute() {
        $this->runWithUploadDir(function ($upload_basedir) {
            file_put_contents($upload_basedir . '/secret.txt', 'top-secret');

            $submitted = codecolorer_simulate_comment_submission('[cc file="secret.txt"][/cc]');

            $this->assertSame('[cc escaped="true"][/cc]', $submitted);
            $this->assertStringNotContainsCompat('top-secret', codecolorer_render_comment($submitted));
            $this->assertStringNotContainsCompat('top-secret', codecolorer_render_comment('[cc file="secret.txt"][/cc]'));
        });
    }

    public function testFileAttributeRefusesSiblingOfUploadsFolder() {
        $this->runWithUploadDir(function ($upload_basedir) {
            file_put_contents($upload_basedir . '/code.txt', 'uploads-code');
            $sibling = $upload_basedir . '-sibling';
            mkdir($sibling);
            file_put_contents($sibling . '/secret.txt', 'sibling-secret');

            try {
                $this->assertStringContainsCompat('uploads-code', codecolorer_highlight('[cc file="code.txt"][/cc]'));
                $rendered = codecolorer_highlight('[cc file="../' . basename($sibling) . '/secret.txt"][/cc]');
            } finally {
                $this->removeDirectory($sibling);
            }

            $this->assertStringNotContainsCompat('sibling-secret', $rendered);
        });
    }

    public function testKsesCannotSynthesizeShortcodeAroundProtectedCode() {
        $rendered = codecolorer_simulate_comment_render('[c<x>c]text <code>[/cc]<img src=x onerror="alert(1)"></code>');

        $this->assertStringNotContainsCompat('<img', $rendered);
    }

    public function testHostileCommentsTakeLittleTime() {
        $payloads = array(
            'opening tags without a closing tag' => str_repeat('[cc[cc[cc[cc[cc ', 1200) . ']' . str_repeat('b', 3000) . '[/cc!',
            'code tags without a closing tag' => str_repeat('<code ', 5000) . '></code',
            'whitespace before a block' => str_repeat(' ', 60000) . 'a[cc]b[/cc]',
            'whitespace in code' => '[cc]a' . str_repeat(' ', 20000) . 'b[/cc]',
            'letters in options' => '[cc ' . str_repeat('a', 20000) . '="]b[/cc]',
        );

        // Patterns are slowest without the JIT compiler, and some sites run without it.
        $jit = ini_set('pcre.jit', '0');
        try {
            foreach ($payloads as $name => $payload) {
                $started = microtime(true);
                $submitted = codecolorer_simulate_comment_submission($payload);
                $rendered = codecolorer_render_comment($payload);
                CodeColorerLoader::callNeutralizeCommentText($payload);

                $this->assertLessThan(1, microtime(true) - $started, $name);
                if (false === strpos($payload, '[/cc]')) {
                    $this->assertStringNotContainsCompat('codecolorer', $rendered, $name);
                } else {
                    $this->assertStringContainsCompat('escaped="true"', $submitted, $name);
                    $this->assertStringContainsCompat('codecolorer-container', $rendered, $name);
                }
            }
        } finally {
            ini_set('pcre.jit', $jit);
        }
    }

    public function testManySmallBlocksAreRestoredInOnePass() {
        $highlighted = CodeColorerLoader::callBeforeHighlightComment(str_repeat('[cc]a[/cc] ', 5900));

        // Highlighting takes time per block; restoring the blocks should not.
        $started = microtime(true);
        $rendered = CodeColorerLoader::callAfterHighlightCodeBlock($highlighted);

        $this->assertLessThan(0.25, microtime(true) - $started);
        $this->assertSame(5900, substr_count($rendered, 'codecolorer-container'));
        $this->assertStringNotContainsCompat('::CODECOLORER_BLOCK_', $rendered);
    }

    public function testDimensionAttributeCannotBreakContainerStyle() {
        $rendered = codecolorer_highlight($this->widthPayload);

        $this->assertStringNotContainsCompat('onmouseover=', $rendered);
        $this->assertStringContainsCompat('function sized(){return 1;}', $rendered);
  }
}
