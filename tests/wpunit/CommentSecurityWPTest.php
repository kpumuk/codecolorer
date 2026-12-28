<?php
/*
CodeColorer WordPress integration tests
https://kpumuk.info/projects/wordpress-plugins/codecolorer
*/

require_once __DIR__ . '/CodeColorerWPTestCase.php';

class CommentSecurityWPTest extends CodeColorerWPTestCase
{
    private function assertRenderedLiteralHtmlIsPreserved($rendered, $literal_text)
    {
        $this->assertStringNotContainsString('<b>', $rendered);
        $this->assertStringContainsString($literal_text, $rendered);
        $this->assertStringContainsString('&lt;', $rendered);
        $this->assertStringContainsString('&lt;/', $rendered);
    }

    /**
     * Assert that HTML has an image with this src. Kses may reorder
     * attributes and close the tag differently between WordPress versions.
     */
    private function assertHasImage($src, $html)
    {
        $processor = new WP_HTML_Tag_Processor($html);
        while ($processor->next_tag('img')) {
            if ($src === $processor->get_attribute('src')) {
                $this->addToAssertionCount(1);
                return;
            }
        }

        $this->fail("No image with src {$src} in:\n{$html}");
    }

    private function withUploadsFile($relative_path, $contents, $callback)
    {
        $uploads = wp_upload_dir();
        $file_path = path_join($uploads['basedir'], $relative_path);
        $directory = dirname($file_path);

        wp_mkdir_p($directory);
        file_put_contents($file_path, $contents);

        try {
            $callback($relative_path);
        } finally {
            if (file_exists($file_path)) {
                unlink($file_path);
            }

            while ($directory !== $uploads['basedir'] && is_dir($directory)) {
                @rmdir($directory);
                $directory = dirname($directory);
            }
        }
    }

    public function test_comment_submission_preserves_shortcode_but_renders_safely()
    {
        $post_id = self::factory()->post->create(
            array(
                'post_status' => 'publish',
                'comment_status' => 'open',
            )
        );
        $payload = '[cc class=\'"><script>window.__codecolorer_poc="comment"</script><div \']function x(){return 1;}[/cc]';

        $comment_id = $this->createApprovedComment($post_id, $payload);
        $comment = get_comment($comment_id);
        $rendered = $this->renderComment($comment_id);

        $this->assertSame('[cc escaped="true"]function x(){return 1;}[/cc]', $comment->comment_content);
        $this->assertStringNotContainsString('<script>', $rendered);
        $this->assertStringNotContainsString('codecolorer_poc', $rendered);
        $this->assertStringContainsString('function x(){return 1;}', $rendered);
    }

    public function test_disabled_code_block_escapes_html_in_comments()
    {
        $post_id = self::factory()->post->create(
            array(
                'post_status' => 'publish',
                'comment_status' => 'open',
            )
        );
        $payload = '[cc no_cc="true"]<script>window.__codecolorer_poc="disabled"</script>[/cc]';

        $comment_id = $this->createApprovedComment($post_id, $payload);
        $rendered = $this->renderComment($comment_id);

        $this->assertStringNotContainsString('<script>', $rendered);
        $this->assertStringContainsString('&lt;script&gt;', $rendered);
    }

    public function test_comment_short_code_php_block_preserves_literal_html()
    {
        $post_id = self::factory()->post->create(
            array(
                'post_status' => 'publish',
                'comment_status' => 'open',
            )
        );
        $payload = '[cc_php]<b>tag</b>[/cc_php]';

        $comment_id = $this->createApprovedComment($post_id, $payload);
        $comment = get_comment($comment_id);
        $rendered = $this->renderComment($comment_id);

        $this->assertSame('[cc_php escaped="true"]&lt;b&gt;tag&lt;/b&gt;[/cc_php]', $comment->comment_content);
        $this->assertRenderedLiteralHtmlIsPreserved($rendered, 'tag');
    }

    public function test_comment_inline_short_code_php_block_preserves_literal_html()
    {
        $post_id = self::factory()->post->create(
            array(
                'post_status' => 'publish',
                'comment_status' => 'open',
            )
        );
        $payload = '[cci_php]<b>tag</b>[/cci_php]';

        $comment_id = $this->createApprovedComment($post_id, $payload);
        $comment = get_comment($comment_id);
        $rendered = $this->renderComment($comment_id);

        $this->assertSame('[cci_php escaped="true"]&lt;b&gt;tag&lt;/b&gt;[/cci_php]', $comment->comment_content);
        $this->assertRenderedLiteralHtmlIsPreserved($rendered, 'tag');
    }

    public function test_kses_cannot_synthesize_shortcode_around_protected_code()
    {
        $post_id = self::factory()->post->create(
            array(
                'post_status' => 'publish',
                'comment_status' => 'open',
            )
        );
        $payload = '[c<x>c]text <code>[/cc]<img src=x onerror="alert(document.domain)"></code>';

        $comment_id = $this->createApprovedComment($post_id, $payload);
        $rendered = $this->renderComment($comment_id);

        $this->assertStringNotContainsString('<img', $rendered);
        $this->assertStringNotContainsString('onerror="', $rendered);
    }

    public function test_code_block_inside_attribute_cannot_break_out_of_tag()
    {
        $post_id = self::factory()->post->create(
            array(
                'post_status' => 'publish',
                'comment_status' => 'open',
            )
        );
        $payload = '<a title="[cc]x[/cc]">q</a> <a href="https://x.test/ onmouseover=alert(1) x=">r</a>';

        $comment_id = $this->createApprovedComment($post_id, $payload);
        $comment = get_comment($comment_id);

        $this->assertStringContainsString('title=""', $comment->comment_content);
        $this->assertNoLiveMarkup($comment->comment_content);
        $this->assertNoLiveMarkup($this->renderComment($comment_id));
    }

    public function test_html_after_comment_edit_is_filtered_on_display()
    {
        $post_id = self::factory()->post->create(
            array(
                'post_status' => 'publish',
                'comment_status' => 'open',
            )
        );
        $comment_id = $this->createApprovedComment($post_id, 'first version');

        wp_update_comment(
            wp_slash(
                array(
                    'comment_ID' => $comment_id,
                    'comment_content' => '[cc]text <code>[/cc&#129;]<img src=x onerror="alert(1)"></code>',
                )
            )
        );
        $rendered = $this->renderComment($comment_id);

        $this->assertStringNotContainsString('<img', $rendered);
    }

    public function test_unfiltered_html_author_keeps_html_around_code()
    {
        $post_id = self::factory()->post->create(
            array(
                'post_status' => 'publish',
                'comment_status' => 'open',
            )
        );
        $admin_id = self::factory()->user->create(array('role' => 'administrator'));
        if (is_multisite()) {
            grant_super_admin($admin_id);
        }
        $comment_id = self::factory()->comment->create(
            array(
                'comment_post_ID' => $post_id,
                'user_id' => $admin_id,
                'comment_content' => '<img src="https://example.com/a.png" alt="a"> [cc]x[/cc]',
            )
        );
        $rendered = $this->renderComment($comment_id);

        $this->assertHasImage('https://example.com/a.png', $rendered);
        $this->assertStringContainsString('codecolorer-container', $rendered);
    }

    public function test_unfiltered_html_author_comment_is_still_filtered_for_scripts()
    {
        $post_id = self::factory()->post->create(
            array(
                'post_status' => 'publish',
                'comment_status' => 'open',
            )
        );
        $admin_id = self::factory()->user->create(array('role' => 'administrator'));
        if (is_multisite()) {
            grant_super_admin($admin_id);
        }
        // An author without unfiltered_html may edit an admin's comment through kses.
        $comment_id = self::factory()->comment->create(
            array(
                'comment_post_ID' => $post_id,
                'user_id' => $admin_id,
                'comment_content' => '[cc]text <code>[/cc]<img src=x onerror="alert(1)"></code>',
            )
        );
        $rendered = $this->renderComment($comment_id);

        $this->assertStringNotContainsString('onerror', $rendered);
    }

    public function test_span_classes_are_reduced_to_note_mentions()
    {
        $post_id = self::factory()->post->create(
            array(
                'post_status' => 'publish',
                'comment_status' => 'open',
            )
        );
        $comment_id = $this->createRawComment($post_id, '[cc]a <code>[/cc]<span class="wp-note-mention user-1 screen-reader-text">b</span></code>');
        $rendered = $this->renderComment($comment_id);

        $this->assertStringNotContainsString('screen-reader-text', $rendered);
    }

    public function test_link_uncovered_at_display_gets_ugc_rel()
    {
        $post_id = self::factory()->post->create(
            array(
                'post_status' => 'publish',
                'comment_status' => 'open',
            )
        );
        $comment_id = $this->createRawComment($post_id, '[cc]a <code>[/cc]<a href="https://example.com/" rel="author">b</a></code>');
        $rendered = $this->renderComment($comment_id);

        $this->assertStringContainsString('nofollow ugc"', $rendered);
    }

    public function test_link_with_apostrophe_keeps_its_url()
    {
        $post_id = self::factory()->post->create(
            array(
                'post_status' => 'publish',
                'comment_status' => 'open',
            )
        );
        $comment_id = $this->createApprovedComment($post_id, "<a href=\"https://example.com/it's\">x</a>");
        $rendered = $this->renderComment($comment_id);

        $this->assertStringNotContainsString('&amp;', $rendered);
        $this->assertStringContainsString('nofollow ugc', $rendered);
    }

    public function test_allowed_html_filter_replacing_the_list_keeps_code_blocks()
    {
        $post_id = self::factory()->post->create(
            array(
                'post_status' => 'publish',
                'comment_status' => 'open',
            )
        );
        $comment_id = $this->createApprovedComment($post_id, '<b>hi</b> [cc]echo 1;[/cc]');
        $replace = function () {
            return array('b' => array());
        };

        add_filter('codecolorer_comment_allowed_html', $replace);
        $rendered = $this->renderComment($comment_id);
        remove_filter('codecolorer_comment_allowed_html', $replace);

        $this->assertStringContainsString('codecolorer-container', $rendered);
        $this->assertStringNotContainsString('CODECOLORER_BLOCK', $rendered);
    }

    public function test_allowed_html_filter_widens_display_allowlist()
    {
        $post_id = self::factory()->post->create(
            array(
                'post_status' => 'publish',
                'comment_status' => 'open',
            )
        );
        // An imported comment saved without kses and without a user.
        $comment_id = self::factory()->comment->create(
            array(
                'comment_post_ID' => $post_id,
                'comment_content' => '<img src="https://example.com/cat.jpg" alt="cat"> [cc]x[/cc]',
            )
        );
        $allow_img = function ($allowed) {
            $allowed['img'] = array('src' => true, 'alt' => true);
            return $allowed;
        };

        $this->assertStringNotContainsString('<img', $this->renderComment($comment_id));

        add_filter('codecolorer_comment_allowed_html', $allow_img);
        $rendered = $this->renderComment($comment_id);
        remove_filter('codecolorer_comment_allowed_html', $allow_img);

        $this->assertHasImage('https://example.com/cat.jpg', $rendered);
    }

    public function test_comment_file_attribute_is_ignored()
    {
        $post_id = self::factory()->post->create(
            array(
                'post_status' => 'publish',
                'comment_status' => 'open',
            )
        );

        $this->withUploadsFile('codecolorer-tests/comment-secret.txt', 'top-secret', function ($relative_path) use ($post_id) {
            $payload = '[cc file="' . $relative_path . '"][/cc] <code file="' . $relative_path . '"></code>';

            $comment_id = $this->createApprovedComment($post_id, $payload);
            $raw_id = $this->createRawComment($post_id, $payload);

            $this->assertStringNotContainsString('file=', get_comment($comment_id)->comment_content);
            $this->assertStringNotContainsString('top-secret', $this->renderComment($comment_id));
            $this->assertStringNotContainsString('top-secret', $this->renderComment($raw_id));
            $this->assertStringNotContainsString('file=', get_comment_text($raw_id));
        });
    }

    public function test_post_file_attribute_reads_only_from_uploads_folder()
    {
        $this->withUploadsFile('codecolorer-tests/post-code.txt', 'post-code', function ($relative_path) {
            $this->assertStringContainsString('post-code', $this->renderContent('[cc file="' . $relative_path . '"][/cc]'));
        });

        $uploads = wp_upload_dir();
        $sibling = $uploads['basedir'] . '-codecolorer-sibling';
        wp_mkdir_p($sibling);
        file_put_contents($sibling . '/secret.txt', 'sibling-secret');
        try {
            $rendered = $this->renderContent('[cc file="../' . basename($sibling) . '/secret.txt"][/cc]');
        } finally {
            unlink($sibling . '/secret.txt');
            rmdir($sibling);
        }

        $this->assertStringNotContainsString('sibling-secret', $rendered);
        $this->assertStringContainsString('not in uploads folder', $rendered);
    }

    public function storedXssPayloads()
    {
        return array(
            'img inside code tag' => array('<code><img src=x onerror="document.title=\'CC_XSS_A\'"></code>'),
            'img inside shortcode' => array('[cc]<img src=x onerror="document.title=\'CC_XSS_B\'">[/cc]'),
            'code tag attributes' => array('<code onmouseover="document.title=\'CC_XSS_C\'" style="position:fixed;inset:0;z-index:99999">hover me</code>'),
            'shortcode option text' => array('[cc class=\'"><script>document.title="CC_XSS_D"</script><div \']x[/cc]'),
            'block inside attribute' => array('<a href="https://example.com/" title=\'[cc " onmouseover="document.title=1" x="]x[/cc]\'>q</a>'),
        );
    }

    /**
     * @dataProvider storedXssPayloads
     */
    public function test_stored_comment_code_blocks_are_inert($payload)
    {
        $post_id = self::factory()->post->create(array('post_status' => 'publish', 'comment_status' => 'open'));
        $comment_id = $this->createApprovedComment($post_id, $payload);
        $comment = get_comment($comment_id);

        $this->assertNoLiveMarkup($comment->comment_content);
        $this->assertStringNotContainsString('CC_XSS', implode(' ', $this->tagsOf($comment->comment_content)));
        $this->assertNoLiveMarkup(get_comment_text($comment));
        $this->assertNoLiveMarkup($this->renderLatestComments());
        $this->assertNoLiveMarkup($this->renderComment($comment_id));

        // Saving the stored text again, as a moderator's edit does, changes nothing.
        wp_update_comment(wp_slash(array('comment_ID' => $comment_id, 'comment_content' => $comment->comment_content)));
        $this->assertSame($comment->comment_content, get_comment($comment_id)->comment_content);
    }

    /**
     * Comment text as CodeColorer 0.12.1 stored the payloads above.
     */
    public function rawStoredPayloads()
    {
        $payloads = $this->storedXssPayloads();
        $payloads['block inside attribute'] = array('<a href="https://example.com/" title="[cc " onmouseover="document.title=1" x="]x[/cc]" rel="nofollow ugc">q</a>');

        return $payloads;
    }

    /**
     * @dataProvider rawStoredPayloads
     */
    public function test_comments_stored_raw_by_old_versions_are_neutralized_on_read($payload)
    {
        $post_id = self::factory()->post->create(array('post_status' => 'publish', 'comment_status' => 'open'));
        $comment_id = $this->createRawComment($post_id, $payload);

        $this->assertNoLiveMarkup(get_comment_text($comment_id));
        $this->assertNoLiveMarkup($this->renderLatestComments());
        $this->assertNoLiveMarkup($this->renderComment($comment_id));
    }

    public function test_old_raw_comment_displays_as_before()
    {
        $post_id = self::factory()->post->create(array('post_status' => 'publish', 'comment_status' => 'open'));
        $comment_id = $this->createRawComment($post_id, 'See [cc lang="php"]<?php echo "<b>" . $a[1]; ?>[/cc] here');

        $rendered = $this->renderComment($comment_id);

        $this->assertStringContainsString('codecolorer-container php', $rendered);
        $this->assertSame('<?php echo "<b>" . $a[1]; ?>', $this->displayedCode($rendered));
    }

    public function exactCodeCases()
    {
        $code = "<?php echo \"a&b\" . 'c' . '&lt;&amp;&#65;&#x263A;' . \$x[0]; // [/c] [b] <b>\u{00FC} \u{65E5}\u{672C} ?>";

        return array(
            'shortcode' => array('[cc lang="php"]%s[/cc]', $code),
            'shortcode with line numbers' => array('[cc lang="php" line_numbers="true"]%s[/cc]', $code),
            'suffixed inline shortcode' => array('[cci_php]%s[/cci_php]', $code),
            'suffixed block shortcode' => array('[ccn_php]%s[/ccn_php]', $code),
            'code tag' => array('<code lang="php">%s</code>', $code),
            'escaped shortcode keeps entities once decoded' => array('[cc escaped="true" lang="php"]&amp;#65; &lt;b&gt;[/cc]', '&#65; <b>'),
        );
    }

    /**
     * @dataProvider exactCodeCases
     */
    public function test_comment_code_is_displayed_exactly_as_typed($template, $expected)
    {
        $post_id = self::factory()->post->create(array('post_status' => 'publish', 'comment_status' => 'open'));
        $payload = false === strpos($template, '%s') ? $template : sprintf($template, $expected);
        $comment_id = $this->createApprovedComment($post_id, $payload);

        $rendered = $this->renderComment($comment_id);
        $this->assertSame($expected, $this->displayedCode($rendered));
        if (false !== strpos($template, 'line_numbers') || false !== strpos($template, 'ccn_')) {
            $this->assertStringContainsString('line-numbers', $rendered);
        }

        $comment = get_comment($comment_id);
        wp_update_comment(wp_slash(array('comment_ID' => $comment_id, 'comment_content' => $comment->comment_content)));
        $this->assertSame($comment->comment_content, get_comment($comment_id)->comment_content);
        $this->assertSame($expected, $this->displayedCode($this->renderComment($comment_id)));
    }

    public function test_post_escaped_block_keeps_legacy_decoding()
    {
        // The readme taught this double-encoded form for showing a shortcode.
        $rendered = $this->renderContent('[cce_bash]&amp;#91;cc lang="html"]&lt;b&gt;&amp;#91;/cc][/cce_bash]');

        $this->assertSame('[cc lang="html"]<b>[/cc]', $this->displayedCode($rendered));
    }

    /**
     * Text of the highlighted code in rendered HTML, without line numbers.
     */
    private function displayedCode($html)
    {
        $html = preg_replace('#<td class="line-numbers">.*?</td>#s', '', $html);
        if (preg_match('#<(?:div|span) class="[a-z0-9]+ codecolorer"[^>]*>(.*)</(?:div|span)></(?:div|code)>#s', $html, $m)
            || preg_match('#<span class="[a-z0-9]+">(.*)</span></code>#s', $html, $m)) {
            $html = $m[1];
        }
        $html = str_replace(array('<br />', '&nbsp;'), array("\n", ' '), $html);

        return html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function tagsOf($html)
    {
        preg_match_all('#<[^>]*>#', $html, $m);
        return $m[0];
    }

    public function test_opening_tags_without_a_closing_tag_do_not_slow_a_new_comment()
    {
        $post_id = self::factory()->post->create(array('post_status' => 'publish', 'comment_status' => 'open'));
        // Every "[cc" opens a shortcode whose suffix is the rest of its word,
        // and no closing tag repeats any of them.
        $payload = str_repeat('[cc[cc[cc[cc[cc ', 3800) . ']' . str_repeat('b', 3000) . '[/cc!';

        $started = microtime(true);
        $comment_id = $this->createApprovedComment($post_id, $payload);
        $elapsed = microtime(true) - $started;

        $this->assertLessThan(2, $elapsed);
        $this->assertSame($payload, get_comment($comment_id)->comment_content);
    }

    public function resourcePayloads()
    {
        return array(
            'huge highlight range' => array('[cc highlight="1-9000000"]x[/cc]'),
            'huge tab size' => array("[cc tab_size=\"20000000\"]a\tb[/cc]"),
            'large tab size' => array("[cc tab_size=\"200000\"]a\tb[/cc]"),
            'unknown language' => array('[cc lang="nosuchlang"]x[/cc]'),
        );
    }

    /**
     * @dataProvider resourcePayloads
     */
    public function test_held_comment_options_cannot_exhaust_resources($payload)
    {
        // Core skips its link check, which renders the comment, when every
        // comment is held, so the first render is the moderator's.
        update_option('comment_moderation', '1');
        $post_id = self::factory()->post->create(array('post_status' => 'publish', 'comment_status' => 'open'));
        $comment_id = wp_new_comment(
            wp_slash(
                array(
                    'comment_post_ID' => $post_id,
                    'comment_author' => 'CodeColorer Test',
                    'comment_author_email' => 'codecolorer@example.com',
                    'comment_author_url' => '',
                    'comment_content' => $payload,
                    'user_id' => 0,
                    'comment_author_IP' => '127.0.0.1',
                    'comment_agent' => 'phpunit',
                )
            ),
            true
        );
        $this->assertNotWPError($comment_id);
        $this->assertSame('0', get_comment($comment_id)->comment_approved);

        // The CLI has no memory limit; use the one a site runs with.
        $limit = ini_set('memory_limit', '128M');
        try {
            $rendered = $this->renderComment($comment_id);
        } finally {
            ini_set('memory_limit', $limit);
        }

        $this->assertStringContainsString('codecolorer-container', $rendered);
        $this->assertLessThan(2000, strlen($rendered));
        $this->assertStringNotContainsString('GeSHi Error', $rendered);
        $this->assertStringNotContainsString(ABSPATH, $rendered);
    }
}
