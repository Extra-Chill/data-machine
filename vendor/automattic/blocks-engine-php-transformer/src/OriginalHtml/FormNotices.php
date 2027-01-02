<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\OriginalHtml;

/**
 * The short texts in a form and right beside it.
 *
 * A design often says there that nothing is sent, which is no longer so once
 * WordPress receives the form. What a sentence means is not decided here: the
 * words stay as they are, and whoever reads the report can tell.
 */
final class FormNotices
{
    /** Longer ones tell about something else. */
    private const LONGEST = 250;
    /** How many are taken in the form and in what opens when it is sent, and how many on each side of it. */
    private const INSIDE = 6;
    private const BESIDE = 2;
    /** What a field or a button is called, and titles. */
    private const NAMES = array('label' => 1, 'legend' => 1, 'button' => 1, 'a' => 1, 'summary' => 1, 'h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1, 'dt' => 1, 'nav' => 1, 'script' => 1, 'style' => 1, 'svg' => 1, 'math' => 1, 'noscript' => 1, 'template' => 1, 'textarea' => 1, 'select' => 1, 'iframe' => 1, 'form' => 1);

    /** @param ?SourceNode $shown What the design shows when the form is sent. @return list<string> */
    public static function near(SourceNode $form, ?SourceNode $shown): array
    {
        $found = array_merge(array_slice(self::texts($form), 0, self::INSIDE), null === $shown ? array() : array_slice(self::texts($shown), 0, self::INSIDE));
        $before = $after = array();
        // Up to the main part of the page or its pop-up, but not past another form.
        for ($node = $form; null !== $node->parent && !in_array($node->tag, array('dialog', 'main', 'header', 'footer', 'body'), true); $node = $node->parent) {
            $isAfter = false;
            $sides = array(array(), array());
            foreach ($node->parent->visibleChildren() as $child) {
                if ($child === $node) $isAfter = true;
                elseif ($child->isElement() && null !== $child->find(static fn(SourceNode $inner): bool => 'form' === $inner->tag)) break 2;
                elseif ($child !== $shown && !isset(self::NAMES[$child->tag])) array_push($sides[(int) $isAfter], ...self::texts($child));
            }
            $before = array_merge($sides[0], $before);
            $after = array_merge($after, $sides[1]);
        }

        return array_values(array_unique(array_merge(array_slice($before, -self::BESIDE), $found, array_slice($after, 0, self::BESIDE))));
    }

    /** Each text whole, with the links and bold words in it. @return list<string> */
    private static function texts(SourceNode $node): array
    {
        if (!$node->isElement() || $node->opaque) return array();
        $texts = array();
        foreach ($node->visibleChildren() as $child) {
            if ('text' === $child->type && !$child->isBlank()) {
                $text = Whitespace::collapse($node->text());

                return 1 === preg_match('/\p{L}/u', $text) && 1 === preg_match('/^.{1,' . self::LONGEST . '}$/u', $text) ? array($text) : array();
            }
            if ($child->isElement() && !isset(self::NAMES[$child->tag])) array_push($texts, ...self::texts($child));
        }

        return $texts;
    }
}
