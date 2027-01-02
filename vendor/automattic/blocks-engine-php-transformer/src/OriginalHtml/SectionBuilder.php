<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\OriginalHtml;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;

/**
 * Turns the body of one page into blocks without changing its HTML.
 *
 * Each section becomes one `core/html` block holding the source's own markup.
 * Where words, photos and lists stand, core paragraph, heading, image and list
 * blocks stand instead, so they can be edited in place; the theme prints them
 * as the source wrote them. Groups of like items become core groups, so a card
 * can be copied or moved. No block type of ours is used.
 */
final class SectionBuilder
{
    /** A paragraph that only gives its words to the tag around it. */
    public const INLINE_TEXT = 'is-inline-text';
    /** What core's blocks hold by themselves. */
    private const IMAGE_ATTRIBUTES = array('class', 'id', 'src', 'alt', 'title');
    private const GROUP_ATTRIBUTES = array('class', 'id');

    private const FORMATTING = array('em' => 1, 'strong' => 1, 'b' => 1, 'i' => 1, 'u' => 1, 's' => 1, 'br' => 1, 'code' => 1, 'mark' => 1, 'small' => 1, 'sub' => 1, 'sup' => 1, 'abbr' => 1, 'cite' => 1, 'q' => 1, 'time' => 1, 'kbd' => 1, 'wbr' => 1, 'del' => 1, 'ins' => 1);
    /** Carried whole: nothing inside is text or a photo an editor could change in place. */
    private const WHOLE = array('svg' => 1, 'picture' => 1, 'input' => 1, 'select' => 1, 'textarea' => 1, 'iframe' => 1, 'video' => 1, 'audio' => 1, 'canvas' => 1, 'object' => 1, 'embed' => 1, 'noscript' => 1, 'template' => 1, 'script' => 1, 'style' => 1, 'hr' => 1, 'br' => 1, 'math' => 1, 'progress' => 1, 'meter' => 1);
    private const NO_LOOSE_TEXT = array('table' => 1, 'thead' => 1, 'tbody' => 1, 'tfoot' => 1, 'tr' => 1, 'colgroup' => 1, 'select' => 1, 'dl' => 1);
    private const TEXT_NAMES = array('button' => 'Button', 'a' => 'Link', 'summary' => 'Drop-down title', 'label' => 'Label', 'li' => 'List item', 'th' => 'Table heading', 'td' => 'Table cell', 'figcaption' => 'Caption', 'legend' => 'Label', 'blockquote' => 'Quote', 'address' => 'Address', 'time' => 'Time');
    private const NAMES = array('section' => 'Section', 'header' => 'Header', 'footer' => 'Footer', 'nav' => 'Menu', 'article' => 'Card', 'dialog' => 'Pop-up', 'form' => 'Form', 'ul' => 'List', 'ol' => 'List', 'li' => 'Item', 'aside' => 'Side note', 'details' => 'Drop-down', 'a' => 'Link', 'svg' => 'Icon');
    private const GROUP_NAMES = array('article' => 'Cards', 'li' => 'List', 'details' => 'Drop-downs', 'a' => 'Links', 'figure' => 'Photos');

    /** On a form whose messages WordPress stores. */
    public const SENT_FORM = 'data-send="wordpress"';
    /** What the names of this class' marks on a form have after `data-`. */
    private const MARKS = '(?:send(?:-(?:step|label))?|sent)';

    /** What visitors read once a form is sent, and the button that sends it from the design's own review, by the language of the page. The theme has its own words for the rest. */
    private const WORDS = array(
        'es' => array('Gracias. Su mensaje se ha enviado.', 'Enviar mensaje'),
        'fr' => array('Merci. Votre message a été envoyé.', 'Envoyer le message'),
        'de' => array('Danke. Ihre Nachricht wurde gesendet.', 'Nachricht senden'),
        'it' => array('Grazie. Il messaggio è stato inviato.', 'Invia messaggio'),
        'pt' => array('A mensagem foi enviada. Agradecemos.', 'Enviar mensagem'),
        'nl' => array('Bedankt. Uw bericht is verzonden.', 'Bericht versturen'),
    );
    /** How much of a form's words the report gives. */
    private const EXCERPT = 160;

    /** @var array<string,int> */
    public array $counts = array();
    /** Classes and ids of photos, whose rules the editor's stylesheet needs on the image inside its block. @var array<string,true> */
    public array $photoSelectors = array();
    /** @var list<array<string,mixed>> */
    public array $diagnostics = array();
    /** The headers, footers and menus of the last page, when it was only looked through. @var list<array{SourceNode,string}> */
    public array $found = array();
    /** By area and the number of the group of pages that share it. @var array{header:array<int,array{slug:string,markup:string,pages:array<string,true>}>,footer:array<int,array{slug:string,markup:string,pages:array<string,true>}>} */
    public array $parts = array('header' => array(), 'footer' => array());

    /** Stands for SENT_FORM until the markup is finished. A source cannot know it. */
    private readonly string $mark;
    private string $source = '';
    private string $file = '';
    private ?FormPurpose $forms = null;
    private string $page = '';
    /** @var list<string> */
    private array $scripts = array();
    /** @var list<string> */
    private array $styles = array();
    /** What SharedParts says of the page's parts. @var array<int,array{group:int,attributes:list<array<string,mixed>>}>|null */
    private ?array $shared = null;
    private int $nth = 0;
    /** What the page has on tags of its parts instead of what all pages share. @var list<array<string,mixed>> */
    private array $partAttributes = array();

    /**
     * @param \Closure(string):bool                             $isStyledId Whether a stylesheet names this id.
     * @param null|\Closure(string):?array{id:int,url:string}   $photo      The media library's copy of an asset file.
     * @param null|\Closure(string,string,string):bool         $keeps      Whether the host prints an attribute from a block's settings, by tag, name and value.
     * @param bool                                              $isConnected Whether the host receives the marked forms.
     */
    public function __construct(private readonly SiteAddresses $addresses, private readonly \Closure $isStyledId, private readonly ?\Closure $photo = null, private readonly ?\Closure $keeps = null, private readonly bool $isConnected = false)
    {
        $this->mark = ' data-' . bin2hex(random_bytes(12)) . '-';
    }

    /**
     * @param string $page Short unique name of the page.
     * @param array<int,array{group:int,attributes:list<array<string,mixed>>}>|null $shared What SharedParts says of the page's parts, or null to only look for them.
     * @return array{content:string,main:?array{open:string,close:string},sprite:string,scripts:list<string>,styles:list<string>,part_attributes:list<array<string,mixed>>}
     */
    public function page(SourceNode $body, string $source, string $file, string $page, ?FormPurpose $forms = null, ?array $shared = null): array
    {
        $this->shared = $shared;
        $this->nth = 0;
        $this->forms = $forms;
        $this->source = $source;
        $this->file = $file;
        $this->page = $page;
        $this->scripts = $this->styles = $this->found = $this->partAttributes = array();
        $blocks = array();
        $main = null;
        $sprite = '';
        if ($body->opaque) {
            $blocks[] = $this->htmlBlock('Page', $this->withoutCode($body->children[0]->start ?? $body->openEnd, $body->end, $body), true);
        } else {
            $this->sections($body, null !== $body->findTag('main'), $blocks, $main, $sprite);
        }
        $rows = $this->diagnostics;
        foreach (null === $forms ? array() : FormPurpose::withoutForm($body) as $part) $this->note($part, 'original_html_fields_without_form', 'warning', 'has fields and a button like those of a message, but no form around them. WordPress stores nothing of what visitors write there.', array('reason' => 'no_form', 'advice' => 'If it is there to send the owner something, put the fields and a button with type="submit" in a form with data-send="wordpress".'));
        // The same box on other pages, such as in a footer they share, is one line.
        foreach (array_splice($this->diagnostics, count($rows)) as $row) {
            $at = array_search(array_diff_key($row, array('source_path' => '')), array_map(static fn(array $other): array => array_diff_key($other, array('source_path' => '', 'source_paths' => '')), $rows), true);
            if (false === $at) {
                $this->diagnostics[] = $row + array('source_paths' => array($file));
                continue;
            }
            $this->diagnostics[$at]['source_paths'][] = $file;
            // Two alike on a page are two lines.
            unset($rows[$at]);
        }

        return array('content' => $this->finished(implode("\n\n", $blocks)), 'main' => $main, 'sprite' => $this->finished($sprite), 'scripts' => $this->scripts, 'styles' => $this->styles, 'part_attributes' => $this->partAttributes);
    }

    /** @param list<string> $blocks @param array{open:string,close:string}|null $main */
    private function sections(SourceNode $container, bool $outside, array &$blocks, ?array &$main, string &$sprite): void
    {
        $menus = 'body' === $container->tag ? self::menusAbove($container) : array();
        foreach ($container->realChildren() as $child) {
            if (!$child->isElement()) {
                $blocks[] = $this->htmlBlock('Text', $this->inlineText($this->outer($child)), $outside);
            } elseif ($this->takeCode($child)) {
                continue;
            } elseif ('main' === $child->tag && null === $main && !$child->opaque) {
                $only = $child->realChildren();
                if ($this->fits($child) && ('' !== $child->classes() || null !== $child->attribute('style') || (1 === count($only) && 'div' === $only[0]->tag))) {
                    // Main has a layout of its own, so it has to be there in the editor too: a core group.
                    $blocks[] = $this->mainGroup($child);
                    continue;
                }
                $main = array('open' => $this->cut((int) $child->start, $child->openEnd), 'close' => '</main>');
                $this->sections($child, false, $blocks, $main, $sprite);
            } elseif ('svg' === $child->tag && null !== $child->findTag('symbol')) {
                $sprite .= $this->outer($child);
            } elseif (in_array($child, $menus, true)) {
                $blocks[] = $this->part($child, 'header', $outside);
            } else {
                $blocks[] = $this->block($child, top: true, outside: $outside);
            }
        }
    }

    /** The menus above the page's own content that are in no header. @return list<SourceNode> */
    private static function menusAbove(SourceNode $body): array
    {
        $menus = array();
        $hasMain = null !== $body->findTag('main');
        foreach ($body->realChildren() as $child) {
            if ('main' === $child->tag || (!$hasMain && !in_array($child->tag, array('a', 'header', 'nav', 'script', 'style', 'svg'), true))) break;
            if (!$child->opaque && !in_array($child->tag, array('header', 'footer'), true) && ('nav' === $child->tag || (null !== $child->findTag('nav') && null === $child->findTag('header')))) $menus[] = $child;
        }

        return $menus;
    }

    private function mainGroup(SourceNode $node): string
    {
        $children = $node->realChildren();
        $body = 1 === count($children) && 'div' === $children[0]->tag && !$children[0]->opaque && $this->fits($children[0])
            ? $this->mainGroup($children[0])
            : implode("\n\n", array_filter(array_map(function (SourceNode $child): string {
                if (!$child->isElement()) return $this->inlineText($this->outer($child));

                return $this->takeCode($child) ? '' : $this->block($child, top: true);
            }, $children), static fn(string $block): bool => '' !== $block));

        return $this->group($node, 'main' === $node->tag ? 'Page' : 'Part', $body, true);
    }

    /** The element as a block of its own, so it can be moved, copied or deleted. */
    private function block(SourceNode $node, bool $top = false, bool $outside = false, bool $inPart = false): string
    {
        if (!$inPart && !$node->opaque) {
            if ('header' === $node->tag && null !== $node->findTag('nav')) return $this->part($node, 'header');
            if ('footer' === $node->tag && $top) return $this->part($node, 'footer');
        }
        if (!$top || (!$outside && preg_match('/^(?:img|p|h[1-6]|ul|ol|a)$/', $node->tag))) {
            $native = $this->native($node, $inPart);
            if (null !== $native) return $native;
        }

        return $this->htmlBlock($this->name($node), $this->inside($node, $inPart), $outside);
    }

    /** A header, footer or menu that is a part of its own. Without `$shared` it is only noted, for SharedParts to compare. */
    private function part(SourceNode $node, string $area, bool $outside = false): string
    {
        if (null === $this->shared) {
            $this->found[] = array($node, $area);

            return '';
        }
        $shared = $this->shared[$this->nth++] ?? null;
        // A menu in no header that no other page has stays in its page.
        if (null === $shared) return $this->block($node, top: true, outside: $outside);
        $markup = $this->block($node, inPart: true);
        if (!isset($this->parts[$area][$shared['group']])) {
            $taken = array_column($this->parts[$area], 'slug');
            $slug = $name = array() === $taken ? $area : $area . '-' . $this->page;
            for ($number = 2; in_array($slug, $taken, true); ++$number) $slug = $name . '-' . $number;
            $this->parts[$area][$shared['group']] = array('slug' => $slug, 'markup' => $this->finished($markup), 'pages' => array());
        }
        $slug = $this->parts[$area][$shared['group']]['slug'];
        $this->parts[$area][$shared['group']]['pages'][$this->file] = true;
        foreach ($shared['attributes'] as $row) $this->partAttributes[] = array('slug' => $slug) + $row;
        $this->count('template-part');

        return '<!-- wp:template-part ' . BlockAttributes::encode(array('slug' => $slug, 'area' => $area), JSON_THROW_ON_ERROR) . ' /-->';
    }

    /** Say which pages have the same box without a form, and which a header or footer of their own, as a change to the others' does not reach them. */
    public function reportParts(): void
    {
        foreach ($this->diagnostics as &$row) if (count($row['source_paths'] ?? array()) > 1) $row['message'] .= sprintf(' It is on these pages: %s.', implode(', ', $row['source_paths']));
        unset($row);
        foreach ($this->parts as $area => $parts) {
            $pages = array();
            foreach ($parts as $part) foreach (array_keys($part['pages']) as $file) $pages[$file][] = $part['slug'];
            $ways = array_count_values(array_map(static fn(array $slugs): string => implode(', ', $slugs), $pages));
            if (count($ways) < 2) continue;
            arsort($ways);
            $own = array_filter($pages, static fn(array $slugs): bool => implode(', ', $slugs) !== array_key_first($ways));
            $files = array_map(strval(...), array_keys($own));
            $this->diagnostics[] = array('code' => 'original_html_parts_differ', 'severity' => 'info', 'source_path' => $files[0], 'source_paths' => $files, 'area' => $area, 'message' => sprintf('Some pages have a %s of their own, because its words, links or parts differ from those of the other pages: %s.', $area, implode(', ', array_map(static fn(string|int $file, array $slugs): string => $file . ' (' . implode(', ', $slugs) . ')', array_keys($own), $own))), 'advice' => sprintf('A change to one %s does not reach the others. Make a change that is for the whole site in each of them.', $area));
        }
    }

    /** A core block that says the same as the element, or null when none does. */
    private function native(SourceNode $node, bool $inPart): ?string
    {
        if ($node->opaque) return null;
        $tag = $node->tag;
        if ('img' === $tag && '' !== (string) $node->attribute('src') && $this->fits($node)) return $this->image($node);
        $plain = $this->isPlain($node) && $node->hasText() && $this->isInline($node);
        $class = $node->classes();
        $attributes = '' === $class ? array() : array('className' => $class);
        if ('p' === $tag && $plain) return $this->core('paragraph', $attributes, '<p' . self::attributes($node, 'wp-block-paragraph') . '>' . Whitespace::trim($this->inner($node)) . '</p>');
        if (preg_match('/^h([1-6])$/', $tag, $level) && $plain) {
            return $this->core('heading', ('2' === $level[1] ? array() : array('level' => (int) $level[1])) + $attributes, '<' . $tag . self::attributes($node, 'wp-block-heading') . '>' . Whitespace::trim($this->inner($node)) . '</' . $tag . '>');
        }
        if ('a' === $tag && $node->hasText() && $this->isInline($node) && array() === array_filter($node->realChildren(), static fn(SourceNode $child): bool => $child->isElement() && !isset(self::FORMATTING[$child->tag]))) {
            return $this->inlineText($this->outer($node), 'link');
        }
        if (in_array($tag, array('ul', 'ol'), true) && $this->isPlainList($node)) {
            $items = array_map(function (SourceNode $item): string {
                $class = $item->classes();

                return $this->core('list-item', '' === $class ? array() : array('className' => $class), '<li' . ('' === $class ? '' : ' class="' . self::escape($class) . '"') . '>' . Whitespace::trim($this->inner($item)) . '</li>');
            }, $node->realChildren());

            return $this->core('list', ('ol' === $tag ? array('ordered' => true) : array()) + $attributes, '<' . $tag . self::attributes($node, 'wp-block-list') . '>' . implode("\n\n", $items) . '</' . $tag . '>');
        }
        $id = (string) $node->attribute('id');
        if (null === $node->attribute('style') && ('' === $id || !($this->isStyledId)($id)) && $this->repeats($node) && $this->fits($node)) {
            $children = $node->realChildren();
            $body = implode("\n\n", array_map(fn(SourceNode $child): string => $this->block($child, inPart: $inPart), $children));

            return $this->group($node, 'nav' === $tag ? 'Menu' : (self::GROUP_NAMES[$children[0]->tag] ?? 'Group'), $body);
        }

        return null;
    }

    private function group(SourceNode $node, string $name, string $body, bool $outside = false): string
    {
        $class = $node->classes();
        $rest = $this->otherAttributes($node, self::GROUP_ATTRIBUTES);
        $original = ($outside ? array('outside' => true) : array()) + (array() === $rest ? array() : array('attrs' => $rest));

        return $this->core('group', ('div' === $node->tag ? array() : array('tagName' => $node->tag)) + ('' === $class ? array() : array('className' => $class)) + array('metadata' => array('name' => $name) + (array() === $original ? array() : array('original' => $original))), '<' . $node->tag . self::attributes($node, 'wp-block-group') . '>' . $body . '</' . $node->tag . '>');
    }

    private function image(SourceNode $node): string
    {
        $class = $node->classes();
        $id = (string) $node->attribute('id');
        $rest = $this->otherAttributes($node, self::IMAGE_ATTRIBUTES);
        $source = $this->addresses->resolve((string) $node->attribute('src'), $this->file);
        foreach ('' === $class ? array() : explode(' ', $class) as $name) $this->photoSelectors['.' . $name] = true;
        if ('' !== $id) $this->photoSelectors['#' . $id] = true;
        $file = $this->addresses->assetFile($source);
        $photo = null === $file || null === $this->photo ? null : ($this->photo)($file);
        if (null !== $photo) $source = $photo['url'];
        $title = (string) $node->attribute('title');

        return $this->core(
            'image',
            (null === $photo ? array() : array('id' => $photo['id'])) + ('' === $class ? array() : array('className' => $class)) + array('metadata' => array('original' => (array() === $rest ? array() : array('attrs' => $rest)) + array('src' => $source))),
            '<figure' . self::attributes($node, 'wp-block-image') . '><img src="' . self::escape($source) . '" alt="' . self::escape((string) $node->attribute('alt')) . '"' . (null === $photo ? '' : ' class="wp-image-' . $photo['id'] . '"') . ('' === $title ? '' : ' title="' . self::escape($title) . '"') . '/></figure>'
        );
    }

    /** The element's own HTML, with core blocks standing where the words, photos and lists were. */
    private function inside(SourceNode $node, bool $inPart): string
    {
        if ($node->opaque || isset(self::WHOLE[$node->tag]) || null === $node->start) return $this->withoutCode((int) $node->start, $node->end, $node);
        $open = $this->cut($node->start, $node->openEnd);
        if ('form' === $node->tag && $this->isSent($node)) {
            // The one mark a form needs: the theme sends it through WordPress. A design that shows the message first is sent from there.
            $open = substr($open, 0, -1) . $this->mark . 'send="wordpress"';
            list($thanks, $label) = self::words($node);
            if ('review' === $this->forms?->step($node)['kind']) $open .= $this->mark . 'send-step="review"' . (null === $label ? '' : $this->mark . 'send-label="' . self::escape($label) . '"');
            $open .= (null === $thanks ? '' : $this->mark . 'sent="' . self::escape($thanks) . '"') . '>';
            $this->count('form');
        }
        $close = null !== $node->closeStart ? $this->cut($node->closeStart, $node->end) : (isset(SourceTreeParser::VOID[$node->tag]) ? '' : '</' . $node->tag . '>');
        $loose = !isset(self::NO_LOOSE_TEXT[$node->tag]);
        if ($loose && $this->isInline($node) && $this->hasOwnText($node->visibleChildren())) return $open . $this->inlineText($this->inner($node), $this->hostTag($node)) . $close;
        $markup = '';
        $run = array();
        $flush = function () use (&$run, &$markup, $node, $inPart): void {
            if (array() === $run) return;
            $last = $run[count($run) - 1];
            $markup .= $this->hasOwnText($run)
                ? $this->inlineText($this->cut((int) $run[0]->start, $last->end), $this->hostTag($node))
                : implode('', array_map(fn(SourceNode $child): string => $child->isElement() ? $this->emit($child, $inPart) : $this->outer($child), $run));
            $run = array();
        };
        foreach ($this->writtenChildren($node) as $child) {
            if ($child->isComment()) {
                $flush();
                $markup .= $this->outer($child);
            } elseif ((!$child->isElement() && $loose) || ($child->isElement() && isset(self::FORMATTING[$child->tag]) && ('br' === $child->tag || $child->hasText()) && $this->isInline($child))) {
                $run[] = $child;
            } else {
                $flush();
                // Code is taken out beside this text, which must not join up a block comment.
                $markup .= $child->isElement() ? $this->emit($child, $inPart) : str_replace('<', '&lt;', $this->outer($child));
            }
        }
        $flush();

        return $open . $markup . $close;
    }

    /** What the host says about the form, in the language of the page. @return array{?string,?string} The thank-you and the words of the button. */
    private static function words(SourceNode $form): array
    {
        for ($node = $form; null !== $node && '' === ($node->attribute('lang') ?? ''); $node = $node->parent);

        return self::WORDS[strtolower(substr((string) $node?->attribute('lang'), 0, 2))] ?? array(null, null);
    }

    /** Whether WordPress is to receive this form. What the owner should know about it goes in the report. */
    private function isSent(SourceNode $form): bool
    {
        $found = $this->forms?->of($form) ?? array('purpose' => FormPurpose::OTHER, 'reply' => false);
        if (FormPurpose::SENT === $found['purpose']) {
            if (!$found['reply']) $this->note($form, 'original_html_form_without_reply', 'info', 'is there to send you something, but asks for no email address or phone number that can be recognized, so you may not be able to reply to it.');
            if ($this->forms?->expectsServer($form)) $this->note($form, 'original_html_form_server_missing', 'info', 'was made to go to a server of the design\'s own, which is not part of its files. WordPress receives the message instead.');
            $step = $this->forms?->step($form) ?? array('kind' => 'none', 'part' => null);
            match ($step['kind']) {
                'review' => $this->note($form, 'original_html_form_sent_from_review', 'info', 'first shows visitors what they wrote. That still happens, and a button to send the message is added there. data-send-label on the form changes its words. Without data-send-step the message goes at the first press, and what the design shows is left out.'),
                'other' => $this->note($form, 'original_html_form_own_ending_left_out', 'info', 'shows something of the design\'s own after it is sent. The message goes at the first press, and visitors see a thank-you instead.'),
                default => null,
            };
            $near = $this->isConnected ? FormNotices::near($form, 'review' === $step['kind'] ? $step['part'] : null) : array();
            if (array() !== $near) $this->note($form, 'original_html_form_notice_to_check', 'warning', 'now sends. Check that these words in it and beside it are still true. They were left as they are.', array('texts' => $near, 'advice' => 'Where the words say that nothing is sent, that this is a preview or that a mail app opens, change them on the page.'));

            return true;
        }
        $keep = ' It stays with the design\'s own script, and WordPress stores nothing.';
        $send = 'If it is there to send the owner something, add data-send="wordpress" to the form.';
        match ($found['purpose']) {
            FormPurpose::PRIVATE => $this->leave($form, 'info', 'asks for a password, a card or a sign-in, which WordPress must not store or mail.' . $keep, $found['purpose'], 'If visitors are to sign in or pay here, put a block or plugin made for that in its place.'),
            FormPurpose::OWN_SCRIPT => $this->leave($form, 'info', 'has a script with another address in it, so the script may pass the form on.' . $keep, $found['purpose'], 'If the address is only a link the script shows, or WordPress is to receive the form instead, add data-send="wordpress" to the form.'),
            FormPurpose::KEPT_IN_BROWSER => $this->leave($form, 'info', 'has a script that keeps what is written in the visitor\'s browser.' . $keep, $found['purpose'], $send),
            FormPurpose::FIELD_NOT_RECEIVED => $this->leave($form, 'warning', 'has an answer WordPress would not receive: something to fill in that is not a field of the form to a browser, or that the design\'s script only puts in when it is sent.' . $keep, $found['purpose'], 'Make each answer a field of the form with a name, filled in before it is sent. Then add data-send="wordpress" to the form.'),
            FormPurpose::UNCLEAR => $this->leave($form, 'warning', 'asks for no email address, phone number, or name with room to write, and goes to no mail address, so it may not be a message.' . $keep, $found['purpose'], $send),
            FormPurpose::NO_SEND_BUTTON => $this->leave($form, 'warning', 'asks visitors for an answer, but has no button that sends a form, only one its script hears.' . $keep, $found['purpose'], 'If it is there to send the owner something, give its button type="submit" and add data-send="wordpress" to the form.'),
            FormPurpose::UPLOAD => $this->note($form, 'original_html_form_with_upload_not_sent', 'warning', 'asks for a file, which WordPress would not receive from it. The form is kept as the design wrote it and is not sent.', array('advice' => 'If it can do without the file, take that field out and add data-send="wordpress" to the form.')),
            default => null,
        };

        return false;
    }

    private function leave(SourceNode $form, string $severity, string $says, string $reason, string $advice): void
    {
        $this->note($form, 'original_html_form_left_alone', $severity, $says, array('reason' => $reason, 'advice' => $advice));
    }

    /** @param array<string,mixed> $more What the row has besides. `advice` is there when someone has to decide. */
    private function note(SourceNode $form, string $code, string $severity, string $says, array $more = array()): void
    {
        $id = $form->attribute('id') ?? '';
        $name = $form->tag . ('' !== $id ? '#' . $id : ('' !== $form->classes() ? '.' . str_replace(' ', '.', $form->classes()) : ''));
        $words = (string) preg_replace('/^(.{' . self::EXCERPT . '}).+/us', '$1…', Whitespace::collapse($form->text()));
        $this->diagnostics[] = array('code' => $code, 'severity' => $severity, 'source_path' => $this->file, 'selector' => $name, 'excerpt' => $words) + $more + array('message' => 'The ' . ('form' === $form->tag ? 'form' : 'part') . ' "' . $name . '" ' . $says);
    }

    private function emit(SourceNode $node, bool $inPart): string
    {
        if ($this->takeCode($node)) return '';
        if ('header' === $node->tag && !$inPart && !$node->opaque && null !== $node->findTag('nav')) return $this->part($node, 'header');

        return $this->native($node, $inPart) ?? $this->inside($node, $inPart);
    }

    /** Children the source writes; an implied `<tbody>` stands aside for its rows. @return list<SourceNode> */
    private function writtenChildren(SourceNode $node): array
    {
        $children = array();
        foreach ($node->visibleChildren() as $child) {
            if (null !== $child->start) $children[] = $child;
            else array_push($children, ...$this->writtenChildren($child));
        }

        return $children;
    }

    /**
     * Scripts and styles leave the page's content: WordPress changes characters
     * such as `&&` there. The theme prints them from its own files.
     */
    private function takeCode(SourceNode $node): bool
    {
        if ('script' === $node->tag) {
            $this->scripts[] = $this->code($node);

            return true;
        }
        if ('style' === $node->tag) {
            $this->styles[] = $this->outer($node);

            return true;
        }

        return false;
    }

    /** A script element with the addresses in its attributes and its text rewritten. */
    public function code(SourceNode $script, ?string $source = null, ?string $file = null): string
    {
        $source ??= $this->source;
        $open = $this->addresses->markup(substr($source, (int) $script->start, $script->openEnd - (int) $script->start), $file ?? $this->file);
        $end = $script->closeStart ?? $script->end;
        $type = strtolower((string) $script->attribute('type'));
        $text = substr($source, $script->openEnd, $end - $script->openEnd);

        return $open . ('' === trim($text) || str_contains($type, 'template') ? $text : $this->addresses->script($text, SiteAddresses::directory($file ?? $this->file))) . '</script>';
    }

    /** A stretch of source that is carried whole, except for the code in it. */
    private function withoutCode(int $start, int $end, SourceNode $node): string
    {
        $markup = '';
        // Drawings keep their own styles, and what a template or noscript holds is not the page's yet.
        if (in_array($node->tag, array('svg', 'math', 'template', 'noscript'), true)) return $this->cut($start, $end);
        foreach ($node->findAll(static fn(SourceNode $child): bool => in_array($child->tag, array('script', 'style'), true) && null !== $child->start) as $code) {
            if ($code->start < $start || !$this->takeCode($code)) continue;
            $markup .= $this->cut($start, (int) $code->start);
            $start = $code->end;
        }

        // Taking code out must not join up a block comment.
        return self::inert($markup . $this->cut($start, $end));
    }

    /** Words that keep the tag around them. */
    private function inlineText(string $markup, string $host = ''): string
    {
        list($before, $text, $after) = Whitespace::split($markup);
        $name = 'link' === $host ? 'Link' : (self::TEXT_NAMES[$host] ?? 'Text');

        return $before . $this->core('paragraph', array('metadata' => array('name' => $name), 'className' => self::INLINE_TEXT), '<p class="wp-block-paragraph ' . self::INLINE_TEXT . '">' . $text . '</p>', 'link' === $host ? 'link' : 'text') . $after;
    }

    private function hostTag(SourceNode $node): string
    {
        for ($up = $node; null !== $up; $up = $up->parent) if (in_array($up->tag, array('button', 'a', 'summary'), true)) return $up->tag;

        return $node->tag;
    }

    /** What the block is called in the editor's list. */
    private function name(SourceNode $node): string
    {
        $tag = $node->tag;
        $heading = $node->find(static fn(SourceNode $child): bool => 1 === preg_match('/^h[1-6]$/', $child->tag) || 1 === preg_match('/title|name/', $child->attribute('class') ?? ''));
        $given = (string) $node->attribute('id');
        if ('' === $given) $given = explode(' ', $node->classes())[0];
        if ('' === $given) $given = (string) $node->attribute('aria-label');
        $given = Whitespace::trim((string) preg_replace('/[-_]+/', ' ', $given));
        $kind = self::NAMES[$tag] ?? '';
        if (in_array($tag, array('article', 'li', 'details', 'a', 'div'), true)) {
            $text = mb_substr(Whitespace::trim((string) preg_replace('/' . Whitespace::CHARACTERS . '+/u', ' ', null !== $heading && $heading->hasText() ? $heading->text() : $node->text())), 0, 40);
            if ('' !== $text && 'div' !== $tag) return ('' === $kind ? 'Part' : $kind) . ': ' . $text;
            if ('' !== $text && null !== $heading) return $text;
        }
        if ('' !== $kind) return $kind . ('' !== $given && !in_array($tag, array('nav', 'header'), true) ? ': ' . $given : '');

        return '' === $given ? 'Part' : mb_strtoupper(mb_substr($given, 0, 1)) . mb_substr($given, 1);
    }

    /** Things that repeat: cards, menu links, drop-downs. */
    private function repeats(SourceNode $node): bool
    {
        $children = $node->realChildren();
        if (!in_array($node->tag, array('div', 'ul', 'ol', 'nav', 'section'), true) || count($children) < 2) return false;
        $tag = $children[0]->tag;
        if (!in_array($tag, array('article', 'li', 'a', 'div', 'details', 'figure'), true)) return false;
        foreach ($children as $child) if ($child->tag !== $tag) return false;
        if ('div' !== $tag) return true;
        $first = explode(' ', $children[0]->classes())[0];
        foreach ($children as $child) if ('' === $first || explode(' ', $child->classes())[0] !== $first) return false;

        return true;
    }

    private function isPlainList(SourceNode $list): bool
    {
        $items = $list->realChildren();
        if (array() === $items || !$this->isPlain($list)) return false;
        foreach ($items as $item) {
            $children = $item->realChildren();
            if ('li' !== $item->tag || !$this->isPlain($item) || '' !== (string) $item->attribute('id') || !$item->hasText() || !$this->isInline($item) || (1 === count($children) && 'a' === $children[0]->tag)) return false;
        }

        return true;
    }

    /** Only words and marks on words, so a rich text field can hold it. */
    private function isInline(SourceNode $node): bool
    {
        if ($node->opaque) return false;
        foreach ($node->visibleChildren() as $child) {
            if ($child->isComment()) return false;
            if (!$child->isElement() || 'br' === $child->tag || 'wbr' === $child->tag) continue;
            if ((!isset(self::FORMATTING[$child->tag]) && 'span' !== $child->tag && 'a' !== $child->tag) || !$child->hasText() || !$this->isInline($child)) return false;
        }

        return true;
    }

    /** No attribute a core block would lose: a class, or an id no stylesheet names. */
    private function isPlain(SourceNode $node): bool
    {
        foreach ($node->attributes as $name => $value) {
            if ('class' === $name && '' !== Whitespace::trim($value)) continue;
            if ('id' === $name && '' !== $value && !($this->isStyledId)($value)) continue;

            return false;
        }

        return true;
    }

    /** @param list<SourceNode> $nodes */
    private function hasOwnText(array $nodes): bool
    {
        foreach ($nodes as $node) if (!$node->isElement() && !$node->isBlank()) return true;

        return false;
    }

    /** @param list<string> $except @return array<string,string> */
    /** Whether a block can hold the element: all it has besides what core's block knows may stand in the block's settings. */
    private function fits(SourceNode $node): bool
    {
        foreach ($this->otherAttributes($node, 'img' === $node->tag ? self::IMAGE_ATTRIBUTES : self::GROUP_ATTRIBUTES) as $name => $value) {
            if (null === $this->keeps ? str_starts_with((string) $name, 'on') : !($this->keeps)($node->tag, (string) $name, $value)) return false;
        }

        return true;
    }

    private function otherAttributes(SourceNode $node, array $except): array
    {
        $attributes = array();
        foreach ($node->attributes as $name => $value) {
            if (in_array($name, $except, true)) continue;
            $attributes[$name] = match (true) {
                'srcset' === $name => $this->addresses->srcset($value, $this->file),
                1 === preg_match('/^(?:href|src|poster|action|data-)/', $name) => $this->addresses->resolve($value, $this->file, SiteAddresses::isLink($name)),
                'style' === $name => $this->addresses->css($value, $this->file),
                default => $value,
            };
        }

        return $attributes;
    }

    private function cut(int $start, int $end): string
    {
        return self::inert($this->addresses->markup(substr($this->source, $start, max(0, $end - $start)), $this->file));
    }

    /**
     * Finished markup, in which only the forms this class marked carry a mark.
     *
     * Who receives a form is the site owner's choice. A source that writes the
     * marks itself could have visitors' messages sent to someone else, so there
     * they get another name. This is done last and to everything that reads as a
     * form's tag, wherever it is: a mark cannot hide in a part taken out earlier.
     */
    private function finished(string $markup): string
    {
        if (false !== stripos($markup, 'data-sen')) {
            $markup = $this->withoutForeignMarks($markup);
            // WordPress takes the block comments out before anyone reads the forms, which can move a quote's end.
            $shown = preg_replace('~<!-- /?wp:(?:[^-]++|-(?!->))*+-->~', '', $markup) ?? throw new \RuntimeException('A form of ' . $this->file . ' could not be read.');
            if ($this->withoutForeignMarks($shown) !== $shown) {
                // Markup this twisted loses the names everywhere, not only on its forms.
                $markup = preg_replace('~data-(?=' . self::MARKS . '(?![\w-]))~i', 'data-source-', $markup) ?? throw new \RuntimeException('A form of ' . $this->file . ' could not be read.');
            }
        }

        return str_replace($this->mark, ' data-', $markup);
    }

    private function withoutForeignMarks(string $markup): string
    {
        preg_match_all('~<form(?=[ \t\n\f\r/>])~i', $markup, $forms, PREG_OFFSET_CAPTURE);
        foreach (array_reverse($forms[0]) as list($open, $at)) {
            $at += strlen($open);
            preg_match('~\G(?:' . SourceTreeParser::ATTRIBUTE . ')*+~', $markup, $written, 0, $at);
            $named = preg_replace_callback(
                '~\G' . SourceTreeParser::ATTRIBUTE . '~',
                static fn(array $match): string => preg_match('~^data-' . self::MARKS . '$~i', $match[2])
                    ? $match[1] . 'data-source-' . substr($match[2], 5) . ($match[3] ?? '')
                    : $match[0],
                $written[0] ?? ''
            );
            if (!isset($written[0], $named)) throw new \RuntimeException('A form of ' . $this->file . ' could not be read.');
            $markup = substr_replace($markup, $named, $at, strlen($written[0]));
        }

        return $markup;
    }

    /** The source may hold a block comment of its own. Written this way it means the same to a browser and nothing to WordPress. */
    private static function inert(string $markup): string
    {
        return (string) preg_replace('~(<!--\s*/?)wp:~', '$1wp&#58;', $markup);
    }

    private function outer(SourceNode $node): string
    {
        return $this->cut((int) $node->start, $node->end);
    }

    private function inner(SourceNode $node): string
    {
        return $this->cut($node->openEnd, $node->closeStart ?? $node->end);
    }

    private function htmlBlock(string $name, string $body, bool $outside): string
    {
        return $this->core('html', array('metadata' => array('name' => $name) + ($outside ? array('original' => array('outside' => true)) : array())), $body);
    }

    /** @param array<string,mixed> $attributes */
    private function core(string $name, array $attributes, string $body, ?string $counted = null): string
    {
        $this->count($counted ?? $name);

        return '<!-- wp:' . $name . ' ' . (array() === $attributes ? '' : BlockAttributes::encode($attributes, JSON_THROW_ON_ERROR) . ' ') . "-->\n" . $body . "\n<!-- /wp:" . $name . ' -->';
    }

    private function count(string $kind): void
    {
        $this->counts[$kind] = ($this->counts[$kind] ?? 0) + 1;
    }

    private static function attributes(SourceNode $node, string $blockClass): string
    {
        $id = (string) $node->attribute('id');

        return ('' === $id ? '' : ' id="' . self::escape($id) . '"') . ' class="' . self::escape(rtrim($blockClass . ' ' . $node->classes())) . '"';
    }

    public static function escape(string $value): string
    {
        return str_replace(array('&', '"', '<', '>'), array('&amp;', '&quot;', '&lt;', '&gt;'), $value);
    }
}
