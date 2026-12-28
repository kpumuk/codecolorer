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

    /**
     * Characters a pattern matches with `\s`.
     */
    const WHITESPACE = " \t\n\r\f\v";

    /**
     * The longest suffix, such as `i_php` in `[/cci_php]`, with which a
     * closing tag closes a block. It bounds the work per opening tag.
     */
    const MAX_SUFFIX_LENGTH = 64;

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
        // Shortcodes first, so a <code> tag inside one is part of its code.
        foreach (array(true, false) as $shortcodes) {
            $content = self::replaceCodeBlocks(
                $content,
                $shortcodes,
                !$shortcodes,
                function ($block) use ($content, $comment) {
                    return $this->performHighlightCodeBlock(
                        $block['code'],
                        $block['opts'],
                        $content,
                        $block['suffix'],
                        $block['before'],
                        $block['after'],
                        $comment
                    );
                }
            );
        }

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
        // One pass over the text, where str_replace() reads it once per block.
        // Rendered blocks hold no placeholders, as GeSHi escapes `<`.
        return strtr($content, $this->blocks);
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
     * block's stored form in $blocks under that placeholder.
     */
    private function protectCodeBlocks($content, &$blocks, $slashed)
    {
        return self::replaceCodeBlocks(
            $content,
            true,
            true,
            function ($block) use ($content, &$blocks, $slashed) {
                $parts = array($block['tag'], $block['suffix'], $block['opts'], $block['code']);
                if ($slashed) {
                    $parts = wp_unslash($parts);
                }
                $blockID = $this->getBlockID($content, true, '', '');
                $blocks[$blockID] = $this->storedCodeBlock($parts[0], $parts[1], $parts[2], $parts[3]);

                return $block['before'] . $blockID . $block['after'];
            }
        );
    }

    /**
     * Replace each code block in $content, and the whitespace around it, with
     * what $callback returns for the block. The callback also gets that
     * whitespace, as the block's `before` and `after`.
     */
    private static function replaceCodeBlocks($content, $shortcodes, $codeTags, $callback)
    {
        $result = '';
        $offset = 0;
        foreach (self::findCodeBlocks($content, $shortcodes, $codeTags) as $block) {
            $start = $block['start'];
            while ($start > $offset && false !== strpos(self::WHITESPACE, $content[$start - 1])) {
                $start--;
            }
            $end = $block['end'] + strspn($content, self::WHITESPACE, $block['end']);

            $block['before'] = (string) substr($content, $start, $block['start'] - $start);
            $block['after'] = (string) substr($content, $block['end'], $end - $block['end']);
            $result .= substr($content, $offset, $start - $offset) . $callback($block);
            $offset = $end;
        }

        return $result . substr($content, $offset);
    }

    /**
     * Find the code blocks in $content from left to right. The work grows in
     * step with the length of the content, whatever the content is: a pattern
     * with a back-reference took minutes on a comment with many opening tags
     * and no closing tag.
     *
     * A shortcode opens with `[cc`, a suffix such as `i_php`, and options up
     * to the first `]`. It closes at the first `[/cc`, the same suffix, and
     * `]`. The suffix is the longest start of the text between `[cc` and the
     * next whitespace or `]` that has such a closing tag, and the rest of that
     * text belongs to the options. A `<code` tag ends at the first `>`, and
     * its block at the first `</code>`. Letter case does not matter. The
     * leftmost block wins, so a block never contains another.
     *
     * @param string $content
     * @param bool   $shortcodes Whether to find `[cc]` blocks.
     * @param bool   $codeTags   Whether to find `<code>` blocks.
     * @return array[] Blocks with the offsets `start` and `end`, and the
     *                 strings `tag` ("cc" or "code"), `suffix`, `opts`, `code`.
     */
    private static function findCodeBlocks($content, $shortcodes, $codeTags)
    {
        $lower = strtolower($content);
        $blocks = array();

        $shortcode = $shortcodes ? strpos($lower, '[cc') : false;
        $codeTag = $codeTags ? strpos($lower, '<code') : false;
        $closing = null;
        // Search results that later opening tags reuse.
        $bracket = $angle = $codeEnd = -1;

        while (false !== $shortcode || false !== $codeTag) {
            $block = null;
            if (false !== $shortcode && (false === $codeTag || $shortcode < $codeTag)) {
                $optsEnd = self::findFrom($content, ']', $shortcode + 3, $bracket);
                if (false === $optsEnd) {
                    $shortcode = false;
                    continue;
                }
                if (null === $closing) {
                    $closing = self::findClosingShortcodes($content, $lower);
                }

                foreach ($closing['lengths'] as $length) {
                    $suffix = substr($lower, $shortcode + 3, $length);
                    if (!isset($closing['starts'][$suffix])) {
                        continue;
                    }

                    // Opening tags only move right, so a closing tag that is
                    // before this one is before every later one too.
                    $starts = $closing['starts'][$suffix];
                    $next = &$closing['next'][$suffix];
                    while (isset($starts[$next]) && $starts[$next] < $optsEnd) {
                        $next++;
                    }
                    if (isset($starts[$next])) {
                        $nameEnd = $shortcode + 3 + $length;
                        $block = array(
                            'start'  => $shortcode,
                            'end'    => $starts[$next] + 5 + $length,
                            'tag'    => 'cc',
                            'suffix' => substr($content, $shortcode + 3, $length),
                            'opts'   => substr($content, $nameEnd, $optsEnd - $nameEnd),
                            'code'   => substr($content, $optsEnd + 1, $starts[$next] - $optsEnd - 1),
                        );
                        break;
                    }
                }
                unset($next);

                if (null === $block) {
                    $shortcode = strpos($lower, '[cc', $shortcode + 3);
                    continue;
                }
            } else {
                $optsEnd = self::findFrom($content, '>', $codeTag + 5, $angle);
                $end = false === $optsEnd ? false : self::findFrom($lower, '</code>', $optsEnd + 1, $codeEnd);
                if (false === $end) {
                    $codeTag = false;
                    continue;
                }

                $block = array(
                    'start'  => $codeTag,
                    'end'    => $end + 7,
                    'tag'    => 'code',
                    'suffix' => '',
                    'opts'   => substr($content, $codeTag + 5, $optsEnd - $codeTag - 5),
                    'code'   => substr($content, $optsEnd + 1, $end - $optsEnd - 1),
                );
            }

            $blocks[] = $block;
            if (false !== $shortcode && $shortcode < $block['end']) {
                $shortcode = strpos($lower, '[cc', $block['end']);
            }
            if (false !== $codeTag && $codeTag < $block['end']) {
                $codeTag = strpos($lower, '<code', $block['end']);
            }
        }

        return $blocks;
    }

    /**
     * Index the closing shortcodes of $content: `starts` lists the offsets of
     * the closing tags of each lowercase suffix, in order, `next` counts the
     * ones a scan has passed, and `lengths` lists the lengths of the suffixes,
     * longest first.
     */
    private static function findClosingShortcodes($content, $lower)
    {
        $closing = array('starts' => array(), 'next' => array(), 'lengths' => array());
        for ($start = strpos($lower, '[/cc'); false !== $start; $start = strpos($lower, '[/cc', $start + 4)) {
            $length = strcspn($content, self::WHITESPACE . ']', $start + 4, self::MAX_SUFFIX_LENGTH + 1);
            if ($length > self::MAX_SUFFIX_LENGTH || ']' !== substr($content, $start + 4 + $length, 1)) {
                continue;
            }

            $suffix = substr($lower, $start + 4, $length);
            $closing['starts'][$suffix][] = $start;
            $closing['next'][$suffix] = 0;
            $closing['lengths'][$length] = $length;
        }
        rsort($closing['lengths']);

        return $closing;
    }

    /**
     * Find the first $needle at or after $from. $known keeps the answer, and
     * serves the next call when it still holds, so calls with a growing $from
     * read the text once in total.
     */
    private static function findFrom($haystack, $needle, $from, &$known)
    {
        if (false !== $known && $known < $from) {
            $known = strpos($haystack, $needle, $from);
        }

        return $known;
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
        // Drop leading blank lines and trailing whitespace.
        $text = preg_replace('/^(?:\s*[\r\n])+/', '', rtrim($text, self::WHITESPACE));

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
