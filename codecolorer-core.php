<?php
/*
CodeColorer plugin core part
https://kpumuk.info/projects/wordpress-plugins/codecolorer
*/
/*
    Copyright 2006 - 2026  Dmytro Shteflyuk <kpumuk@kpumuk.info>

    This program is free software; you can redistribute it and/or modify
    it under the terms of the GNU General Public License as published by
    the Free Software Foundation; either version 2 of the License, or
    (at your option) any later version.

    This program is distributed in the hope that it will be useful,
    but WITHOUT ANY WARRANTY; without even the implied warranty of
    MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
    GNU General Public License for more details.

    You should have received a copy of the GNU General Public License
    along with this program; if not, write to the Free Software
    Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA
*/

if (!defined('ABSPATH')) {
    exit;
}

class CodeColorer
{
    private $blocks = array();
    private $comments = array();

    private $geshiExternal = false;

    private $geshi;
    private $optionsPage;

    private $samplePhpCode = '
        [cc_php]
        /**
         * Comment
         */
        function hello() {
          echo "Hello!";
          return null;
        }
        exit();
        [/cc_php]
    ';

    /**
     * Search content for code tags and replace it. $comment says whether the
     * content is a comment, whose code blocks are stored in an exact form and
     * may not load files.
     */
    public function beforeHighlightCodeBlock($content, $comment = false)
    {
        $helper = $this;

        $content = preg_replace_callback(
            '#(\s*)\[cc([^\s\]_]*(?:_[^\s\]]*)?)([^\]]*)\](.*?)\[/cc\2\](\s*)#si',
            function ($matches) use ($helper, $content, $comment) {
                return $helper->performHighlightCodeBlock(
                    $matches[4],
                    $matches[3],
                    $content,
                    $matches[2],
                    $matches[1],
                    $matches[5],
                    $comment
                );
            },
            $content
        );

        $content = preg_replace_callback(
            '#(\s*)\<code(.*?)\>(.*?)\</code\>(\s*)#si',
            function ($matches) use ($helper, $content, $comment) {
                return $helper->performHighlightCodeBlock(
                    $matches[3],
                    $matches[2],
                    $content,
                    '',
                    $matches[1],
                    $matches[4],
                    $comment
                );
            },
            $content
        );

        return $content;
    }

    /**
     * Filter comment HTML outside code blocks when it is displayed: with the
     * post allowlist when the author may post unfiltered HTML, otherwise with
     * the comment allowlist.
     */
    public function beforeHighlightComment($content, $comment = null)
    {
        // Visitors must not read files from the server.
        return $this->filterCommentHtml($this->beforeHighlightCodeBlock($content, true), $comment);
    }

    private function filterCommentHtml($content, $comment)
    {
        if (is_object($comment) && !empty($comment->user_id) && user_can($comment->user_id, 'unfiltered_html')) {
            return $this->finishCommentTags(wp_kses_post($content), false);
        }

        $allowed = wp_kses_allowed_html('pre_comment_content');
        // WordPress 7.1 allows class on span in comments, but keeps only note
        // mention classes.
        $mentionClasses = isset($allowed['span']['class']);

        /**
         * Filters the HTML allowed outside code blocks when a comment is displayed.
         *
         * @param array           $allowed Allowed tags and attributes, as for wp_kses().
         * @param WP_Comment|null $comment The comment being displayed.
         */
        $allowed = (array) apply_filters('codecolorer_comment_allowed_html', $allowed, $comment);

        // Keep the code block placeholders, and rel, which is set below.
        if (!isset($allowed['div'])) {
            $allowed['div'] = array();
        }
        if (!isset($allowed['span'])) {
            $allowed['span'] = array();
        }
        if (isset($allowed['a'])) {
            $allowed['a']['rel'] = true;
        }

        return $this->finishCommentTags(wp_kses($content, $allowed), $mentionClasses);
    }

    /**
     * Apply WordPress's comment link and span rules: add `nofollow ugc` to
     * links, and optionally reduce span classes to note mentions.
     */
    private function finishCommentTags($content, $mentionClasses)
    {
        if (!class_exists('WP_HTML_Tag_Processor')) {
            return $content;
        }

        $processor = new WP_HTML_Tag_Processor($content);
        while ($processor->next_tag()) {
            $tag = $processor->get_tag();
            if ('A' === $tag) {
                $href = $processor->get_attribute('href');
                $add = (is_string($href) && wp_is_internal_link($href)) ? array('ugc') : array('nofollow', 'ugc');
                $rel = $processor->get_attribute('rel');
                $tokens = is_string($rel) ? preg_split('/\s+/', trim($rel), -1, PREG_SPLIT_NO_EMPTY) : array();
                $merged = array_values(array_unique(array_merge($tokens, $add)));
                if ($merged !== $tokens) {
                    $processor->set_attribute('rel', implode(' ', $merged));
                }
            } elseif ('SPAN' === $tag && $mentionClasses) {
                foreach ($processor->class_list() as $token) {
                    if ('wp-note-mention' !== $token && !preg_match('/^user-[1-9][0-9]*$/', $token)) {
                        $processor->remove_class($token);
                    }
                }
            }
        }

        return $processor->get_updated_html();
    }

    public function afterHighlightCodeBlock($content)
    {
        $content = str_replace(array_keys($this->blocks), array_values($this->blocks), $content);

        return $content;
    }

    /**
     * Replace code blocks in a comment being saved with placeholders, so kses
     * leaves the code alone. pre_comment_content passes slashed text.
     */
    public function beforeProtectComment($content)
    {
        return $this->protectCodeBlocks($content, $this->comments, true);
    }

    /**
     * Put the code blocks back after kses, in their stored form.
     */
    public function afterProtectComment($content)
    {
        $content = $this->restoreCodeBlocks($content, $this->comments, true);
        $this->comments = array();

        return $content;
    }

    /**
     * Bring comment text into its stored form when it is read, for comments
     * saved raw by CodeColorer 0.12.1 and earlier.
     */
    public function neutralizeCommentText($content, $comment = null)
    {
        if (false === stripos($content, '[cc') && false === stripos($content, '<code')) {
            return $content;
        }

        $blocks = array();
        $content = $this->protectCodeBlocks($content, $blocks, false);

        return $this->restoreCodeBlocks($this->filterCommentHtml($content, $comment), $blocks, false);
    }

    /**
     * Replace each `[cc]` and `<code>` block with a placeholder, and record the
     * block's stored form in $blocks under that placeholder. The leftmost
     * block wins, so a block never contains another.
     */
    private function protectCodeBlocks($content, &$blocks, $slashed)
    {
        $helper = $this;
        $protected = preg_replace_callback(
            '#\[cc([^\s\]_]*(?:_[^\s\]]*)?)([^\]]*)\](.*?)\[/cc\1\]|\<code(.*?)\>(.*?)\</code\>#si',
            function ($matches) use ($helper, $content, &$blocks, $slashed) {
                $parts = '[' === $matches[0][0]
                    ? array('cc', $matches[1], $matches[2], $matches[3])
                    : array('code', '', $matches[4], $matches[5]);
                if ($slashed) {
                    $parts = wp_unslash($parts);
                }
                $blockID = $helper->getBlockID($content, true, '', '');
                $blocks[$blockID] = $helper->storedCodeBlock($parts[0], $parts[1], $parts[2], $parts[3]);

                return $blockID;
            },
            $content
        );

        // When the pattern fails on unusual input, kses filters the whole text.
        return null === $protected ? $content : $protected;
    }

    /**
     * Put stored code blocks back where their placeholders are in text. A
     * placeholder that kses left inside a tag, attribute, or HTML comment is
     * removed instead, because a code block cannot be there.
     */
    private function restoreCodeBlocks($content, $blocks, $slashed)
    {
        if (empty($blocks)) {
            return $content;
        }

        $inText = $slashed ? wp_slash($blocks) : $blocks;
        $inTag = array_fill_keys(array_keys($blocks), '');

        $result = '';
        $offset = 0;
        $length = strlen($content);
        while ($offset < $length) {
            $tagStart = strpos($content, '<', $offset);
            if (false === $tagStart) {
                $tagStart = $length;
            }
            $result .= strtr(substr($content, $offset, $tagStart - $offset), $inText);
            if ($tagStart === $length) {
                break;
            }
            $tagEnd = self::htmlMarkupEnd($content, $tagStart);
            $result .= strtr(substr($content, $tagStart, $tagEnd - $tagStart), $inTag);
            $offset = $tagEnd;
        }

        return $result;
    }

    /**
     * Find where the markup that starts with `<` at $start ends, following the
     * HTML tokenizer: a tag ends at the first `>` outside a quoted attribute
     * value, a comment at `-->`. Returns $start + 1 when `<` starts text.
     */
    private static function htmlMarkupEnd($html, $start)
    {
        $length = strlen($html);
        $next = substr($html, $start + 1, 1);

        if ('!--' === substr($html, $start + 1, 3)) {
            $end = strpos($html, '-->', $start + 4);
            return false === $end ? $length : $end + 3;
        }

        if ('!' === $next || '?' === $next || ('/' === $next && !self::isAsciiLetter(substr($html, $start + 2, 1)))) {
            $end = strpos($html, '>', $start + 1);
            return false === $end ? $length : $end + 1;
        }

        if ('/' !== $next && !self::isAsciiLetter($next)) {
            return $start + 1;
        }

        $space = " \t\n\r\f";
        $i = $start + 1 + strcspn($html, $space . '/>', $start + 1);
        while ($i < $length) {
            $i += strspn($html, $space . '/', $i);
            if ($i >= $length || '>' === $html[$i]) {
                break;
            }

            // Attribute name; its first character may be "=".
            $i += 1 + strcspn($html, $space . '/>=', $i + 1);
            $i += strspn($html, $space, $i);
            if ($i >= $length || '=' !== $html[$i]) {
                continue;
            }

            $i += 1 + strspn($html, $space, $i + 1);
            if ($i < $length && ('"' === $html[$i] || "'" === $html[$i])) {
                $end = strpos($html, $html[$i], $i + 1);
                $i = false === $end ? $length : $end + 1;
            } else {
                $i += strcspn($html, $space . '>', $i);
            }
        }

        return min($i + 1, $length);
    }

    private static function isAsciiLetter($char)
    {
        return 1 === preg_match('/^[A-Za-z]\z/', $char);
    }

    /**
     * Build the form in which a comment stores a code block: the code entity
     * encoded and marked `escaped`, options limited to known names with plain
     * values. Nothing in it is markup, and storing it again does not change
     * it.
     *
     * @param string $tag    "cc" for a shortcode, "code" for a <code> tag.
     * @param string $suffix Shortcode suffix, such as "i_php".
     * @param string $opts   Option text after the tag name.
     * @param string $code   Code between the opening and closing tags.
     */
    private function storedCodeBlock($tag, $suffix, $opts, $code)
    {
        $options = CodeColorerOptions::parseOptions($opts, $suffix);
        if ($options['escaped']) {
            $code = self::decodeCode($code);
        }

        // Escaped mode moves to the option; keep only known mode letters and
        // a plain language name.
        list($modes, $lang) = array_pad(explode('_', $suffix, 2), 2, '');
        $suffix = preg_replace('/[^isnbwlISNBWL]/', '', $modes);
        if (preg_match('/^[A-Za-z0-9_#+-]+\z/', $lang)) {
            $suffix .= '_' . $lang;
        }

        $attrs = ' escaped="true"';
        foreach (CodeColorerOptions::parseStoredOptions($opts) as $name => $value) {
            $attrs .= ' ' . $name . '="' . $value . '"';
        }

        // Brackets are encoded too, so the code cannot open or close a block.
        $code = strtr($code, array(
            '&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&#039;', '[' => '&#91;', ']' => '&#93;',
        ));

        if ('cc' === $tag) {
            return "[cc{$suffix}{$attrs}]{$code}[/cc{$suffix}]";
        }

        return "<code{$attrs}>{$code}</code>";
    }

    /**
     * Decode HTML entities in code marked `escaped`, once. Comments store
     * their code blocks in this form.
     */
    private static function decodeCode($code)
    {
        return html_entity_decode($code, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Decode code marked `escaped` in posts and other content, as CodeColorer
     * always has: numeric entities left after the first pass are decoded
     * again, so existing posts keep rendering the same.
     */
    private static function decodeLegacyCode($code)
    {
        $code = html_entity_decode($code, ENT_QUOTES);
        $code = preg_replace_callback(
            '~&#x0*([0-9a-f]+);~i',
            function ($matches) {
                return chr(hexdec($matches[1]));
            },
            $code
        );

        return preg_replace_callback(
            '~&#0*([0-9]+);~',
            function ($matches) {
                return chr($matches[1]);
            },
            $code
        );
    }

    /**
     * Perform code highlighting.
     * @SuppressWarnings(PHPMD.ElseExpression)
     */
    private function performHighlightCodeBlock($text, $opts, $content, $suffix = '', $before = '', $after = '', $comment = false)
    {
        // Parse options
        $options = CodeColorerOptions::parseOptions($opts, $suffix);

        // Load code from a file
        if (isset($options['file']) && !$comment) {
            $uploadPath = wp_upload_dir();
            $baseDir = realpath($uploadPath['basedir']);
            $filePath = realpath(path_join($baseDir, $options['file']));
            # Security check: do not allow to display arbitrary files, only the ones from
            # uploads folder. The trailing separator keeps out sibling folders
            # whose names start with the uploads folder's name.
            $basePrefix = rtrim((string) $baseDir, '/\\') . DIRECTORY_SEPARATOR;
            if (false === $baseDir || false === $filePath || 0 !== strncmp($basePrefix, $filePath, strlen($basePrefix)) || !is_file($filePath)) {
                $text = 'Specified file is not in uploads folder, does not exists, or not a file.';
                $options['lang'] = 'text';
            } else {
                $text = file_get_contents($filePath);
            }
        }

        // Preprocess source text
        $text = str_replace(array("\\\"", "\\\'"), array ("\"", "\'"), $text);
        $text = preg_replace('/(< \?php)/i', '<?php', $text);
        $text = preg_replace('/(?:^(?:\s*[\r\n])+|\s+$)/', '', $text);

        if ($options['escaped']) {
            $text = $comment ? self::decodeCode($text) : self::decodeLegacyCode($text);
        }

        $result = '';
        // Check if CodeColorer has been disabled for this particular block
        if (!$options['enabled']) {
            $result = '<code>' . esc_html($text) . '</code>';
        } else {
          // See if we should force a height
            $numLines = count(explode("\n", $text));

            $result = $this->performHighlightGeshi($text, $options);

            $result = $this->addContainer($result, $options, $numLines);
        }

        if ($options['inline']) {
            $blockID = $this->getBlockID($content, false, '<span>', '</span>');
        } else {
            $blockID = $this->getBlockID($content);
        }
        $this->blocks[$blockID] = $result;

        if ($options['inline']) {
            $result = $before . $blockID . $after;
        } else {
            $result = "\n\n$blockID\n\n";
        }

        return $result;
    }

    /**
     * Perform code highlighting using GESHi engine
     */
    private function performHighlightGeshi($content, $options)
    {
        /* Geshi configuration */
        if (!$this->geshi) {
            $this->geshi = new GeSHi();
            $this->geshi->enable_line_numbers(GESHI_NO_LINE_NUMBERS, 1);
            if (is_feed()) {
                $this->geshi->set_overall_style(CodeColorerOptions::feedOverallStyle());
            }
        }

        $geshi = $this->geshi;
        $geshi->set_source($content);
        $geshi->set_language($options['lang']);
        if ($geshi->error()) {
            // GeSHi's error names the server path; show plain text instead.
            $geshi->set_language('text', true);
        }
        $geshi->set_overall_class('codecolorer');
        $geshi->set_tab_width($options['tab_size']);
        if (!is_feed()) {
            $geshi->enable_classes($options['theme'] != 'geshi');
            $geshi->set_overall_style('');
            if ($options['nowrap']) {
                $geshi->set_overall_style('white-space:nowrap');
            }
        } else {
            $geshi->enable_classes(false);
        }
        if (!is_null($options['strict'])) {
            $geshi->enable_strict_mode($options['strict']);
        }
        if (isset($options['no_links']) && $options['no_links']) {
            $geshi->enable_keyword_links(false);
        }
        if (isset($options['highlight'])) {
            $highlight = $this->highlightedLines($options['highlight'], substr_count($content, "\n") + 1);
            $geshi->highlight_lines_extra($highlight);
            $geshi->set_highlight_lines_extra_style('background-color:#ffff66');
        }
        $geshi->set_header_type($options['inline'] ? GESHI_HEADER_NONE : GESHI_HEADER_DIV);

        $result = $geshi->parse_code();

        if ($geshi->error()) {
            return $geshi->error();
        }

        if ($options['line_numbers'] && !$options['inline']) {
            $table = '<table cellspacing="0" cellpadding="0"><tbody><tr><td ';
            if (is_feed()) {
                $table .= 'style="' . CodeColorerOptions::feedLineNumbersStyle() . '"';
            } else {
                $table .= 'class="line-numbers"';
            }
            $table .= '><div>';
            for ($i = 0, $count = substr_count($result, '<br />') + 1; $i < $count; $i++) {
                $table .= ($i + $options['first_line']) . '<br />';
            }
            $result = $table . '</div></td><td>' . $result . '</td></tr></tbody></table>';
        }

        return $result;
    }

    /**
     * Turn a `highlight` option such as "1,3-5" into the sorted line numbers
     * it names, limited to the block's $numLines lines.
     */
    private function highlightedLines($highlight, $numLines)
    {
        $ranges = array();
        foreach (explode(',', $highlight) as $range) {
            list($from, $to) = array_pad(explode('-', $range, 2), 2, null);
            $from = max(1, intval($from));
            $to = min($numLines, is_null($to) ? $from : intval($to));
            if ($from <= $to) {
                $ranges[] = array($from, $to);
            }
        }
        sort($ranges);

        // Merge overlapping ranges so no line is listed twice.
        $lines = array();
        $next = 1;
        foreach ($ranges as $range) {
            for ($i = max($range[0], $next); $i <= $range[1]; $i++) {
                $lines[] = $i;
            }
            $next = max($next, $range[1] + 1);
        }

        return $lines;
    }

    private function addContainer($html, $options, $numLines)
    {
        $lang = $options['lang'];
        $customCSSClass = empty($options['class']) ? '' : ' ' . $options['class'];

        if ($options['inline']) {
            $theme = empty($options['inline_theme']) ? 'default' : $options['inline_theme'];
            $cssClass = 'codecolorer ' . $lang . ' ' . $theme . $customCSSClass;
            $result  = '<code class="' . esc_attr($cssClass) . '">';
            $result .= '<span class="' . esc_attr($lang) . '">' . $html . '</span>';
            $result .= '</code>';
        } else {
            $theme = empty($options['theme']) ? 'default' : $options['theme'];
            $style = '';
            if ($options['nowrap']) {
                $style .= 'overflow:auto;white-space:nowrap;';
            }
            if (is_feed()) {
                $style .= 'border:1px solid #9F9F9F;';
            }
            $style .= $this->getDimensionRule('width', is_feed() ? $options['rss_width'] : $options['width']);
            if ($numLines > $options['lines'] && $options['lines'] > 0) {
                $style .= $this->getDimensionRule('height', $options['height']);
            }

            $cssClass = 'codecolorer-container ' . $lang . ' ' . $theme . $customCSSClass;
            if ($options['noborder']) {
                $cssClass .= ' codecolorer-noborder';
            }
            $result = '<div class="' . esc_attr($cssClass) . '" style="' . esc_attr($style) . '">' . $html . '</div>';
        }

        return $result;
    }

    /**
     * Generate a block ID that will be replaced at the end (after all that
     * crazy WP text work!) with the right code
     */
    private function getBlockID($content, $comment = false, $before = '<div>', $after = '</div>')
    {
        static $num = 0;

        $block = $comment ? 'COMMENT' : 'BLOCK';
        $before = $before . '::CODECOLORER_' . $block . '_';
        $after = '::' . $after;

        // Just do a check to make sure the user
        // hasn't (however unlikely) input block replacements
        // as legit text
        do {
            ++$num;
            $blockID = $before . $num . $after;
        } while (strpos($content, $blockID) !== false);

        return $blockID;
    }

    private function getDimensionRule($dimension, $value)
    {
        if (empty($value)) {
            return '';
        }
        return "$dimension:$value" . (is_numeric($value) ? 'px;' : ';');
    }

    public function showWarning($type, $title, $message)
    {
        $type = sanitize_key($type);
        $dismissUrl = CodeColorerLoader::getDismissNoticeUrl($type);

        echo '<div id="codecolorer-' . esc_attr($type) . '" class="notice notice-warning"><p><strong>' .
            esc_html($title) .
            '</strong> ' .
            wp_kses($message, array('a' => array('href' => array()))) .
            ' <a href="' .
            esc_url($dismissUrl) .
            '">' .
            esc_html__('Close', 'codecolorer') .
            "</a></p></div>\n";
    }

    public function showGeshiWarning()
    {
        if ($this->geshiExternal) {
            $this->showWarning('concurrent', __('CodeColorer has detected a problem.', 'codecolorer'), sprintf(__('We found another plugin based on GeSHi library in your system. CodeColorer will work, but our version of GeSHi contain some patches, so we can\'t guarantee an ideal code highlighting now. Please review your <a href="%1$s">plugins</a>, maybe you don\'t need them all.', 'codecolorer'), admin_url('plugins.php')));
        }
    }

    public function showOptionsPage()
    {
        $page = $this->getOptionsPage();
        $page->show();
    }

    private function getOptionsPage()
    {
        if (!$this->optionsPage) {
            if (!class_exists('CodeColorerAdmin')) {
                $path = dirname(__FILE__);
                if (!file_exists("$path/codecolorer-admin.php")) return false;
                require_once("$path/codecolorer-admin.php");
            }
            $this->optionsPage = new CodeColorerAdmin($this);
        }
        return $this->optionsPage;
    }

    public function getCodeHighlighted($code)
    {
        $content = $this->beforeHighlightCodeBlock($code);
        return $this->afterHighlightCodeBlock($content);
    }

    public function getSampleCodeHighlighted()
    {
        return $this->getCodeHighlighted($this->samplePhpCode);
    }

    public static function &getInstance()
    {
        static $instance = null;

        if (null === $instance) {
            $path = dirname(__FILE__);
            if (!class_exists('CodeColorerOptions')) {
                if (!file_exists("$path/codecolorer-options.php")) {
                    return null;
                }
                require_once("$path/codecolorer-options.php");
            }

            $instance = new CodeColorer();

            # Maybe GeSHi has been loaded by some another plugin?
            if (!class_exists('GeSHi')) {
                if (!file_exists("$path/lib/geshi.php")) {
                    return null;
                }
                require_once("$path/lib/geshi.php");
            } else {
                $instance->geshiExternal = true;
            }
        }

        return $instance;
    }
}
