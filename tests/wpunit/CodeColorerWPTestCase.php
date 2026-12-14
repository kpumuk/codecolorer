<?php
/*
CodeColorer WordPress integration tests
https://kpumuk.info/projects/wordpress-plugins/codecolorer
*/

abstract class CodeColorerWPTestCase extends WP_UnitTestCase
{
    public function set_up()
    {
        parent::set_up();

        $this->resetCodeColorerOptions();
        update_option('comment_registration', 0);
        update_option('comment_moderation', 0);
        update_option('comment_previously_approved', 0);
        update_option('require_name_email', 0);
    }

    protected function resetCodeColorerOptions()
    {
        $defaults = array(
            'codecolorer_css_style' => '',
            'codecolorer_css_class' => '',
            'codecolorer_lines_to_scroll' => 20,
            'codecolorer_width' => 435,
            'codecolorer_height' => 300,
            'codecolorer_rss_width' => 435,
            'codecolorer_line_numbers' => false,
            'codecolorer_disable_keyword_linking' => false,
            'codecolorer_tab_size' => 4,
            'codecolorer_theme' => '',
            'codecolorer_inline_theme' => '',
        );

        foreach ($defaults as $name => $value) {
            update_option($name, $value);
        }
    }

    protected function renderContent($content)
    {
        return apply_filters('the_content', $content);
    }

    protected function createApprovedComment($post_id, $content)
    {
        $comment_id = wp_new_comment(
            wp_slash(
                array(
                    'comment_post_ID' => $post_id,
                    'comment_author' => 'CodeColorer Test',
                    'comment_author_email' => 'codecolorer@example.com',
                    'comment_author_url' => 'https://example.com',
                    'comment_content' => $content,
                    'comment_type' => '',
                    'user_id' => 0,
                    'comment_author_IP' => '127.0.0.1',
                    'comment_agent' => 'phpunit',
                )
            ),
            true
        );

        $this->assertNotWPError($comment_id);
        wp_set_comment_status($comment_id, 'approve');

        return $comment_id;
    }

    /**
     * Store a comment without the save filters, the way CodeColorer 0.12.1
     * and earlier left code blocks.
     */
    protected function createRawComment($post_id, $content)
    {
        return self::factory()->comment->create(
            array(
                'comment_post_ID' => $post_id,
                'comment_content' => $content,
                'comment_approved' => 1,
            )
        );
    }

    /**
     * Render a Latest Comments block that prints whole comments.
     */
    protected function renderLatestComments()
    {
        return do_blocks('<!-- wp:latest-comments {"commentsToShow":50,"displayContent":"full","displayAvatar":false} /-->');
    }

    /**
     * Assert that HTML has no script, image, or inline style, and no event
     * handler attribute.
     */
    protected function assertNoLiveMarkup($html)
    {
        $processor = new WP_HTML_Tag_Processor($html);
        while ($processor->next_tag()) {
            $tag = $processor->get_tag();
            $this->assertNotContains($tag, array('SCRIPT', 'IMG', 'IFRAME', 'SVG'), $html);
            $this->assertSame(array(), (array) $processor->get_attribute_names_with_prefix('on'), $html);
            if ('CODE' === $tag || 'A' === $tag) {
                $this->assertNull($processor->get_attribute('style'), $html);
            }
        }
    }

    protected function renderComment($comment_id)
    {
        $comment = get_comment($comment_id);

        return apply_filters('comment_text', $comment->comment_content, $comment, array());
    }
}
