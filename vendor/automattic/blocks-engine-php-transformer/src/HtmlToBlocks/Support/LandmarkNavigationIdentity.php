<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\ResponsiveCorrespondence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjectionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\RuleMatchSelectorCompilation;
use DOMElement;

/** The source address shared by navigation projections in a route and its isolated chrome. */
final class LandmarkNavigationIdentity
{
    /**
     * Address the source menu, not the presentation that first needs a scope.
     * Position is relative to the landmark so route/body wrappers do not matter
     * and identical menus beside one another still own separate rules.
     */
    public static function forSource(DOMElement $source, AuthorSelectorProjectionState $projections): ?string
    {
        $identity = array();
        $position = array();
        for ($node = $source; $node instanceof DOMElement; $node = $node->parentNode) {
            $tag = strtolower($node->tagName);
            if (in_array($tag, array('html', 'body'), true)) break;
            // A shell may retain a different runtime pose and compile a
            // different subset of author rules than the full route.
            $runtimeClasses = SourceDom::tokens($node->getAttribute(CaptureEvidence::RUNTIME_STATE_CLASSES));
            $classes = array_values(array_filter(SourceDom::tokens($node->getAttribute('class')), static fn(string $class): bool =>
                '' !== $class && !str_starts_with($class, 'blocks-engine-')
                && !in_array($class, $runtimeClasses, true)
                && !str_starts_with($class, RuleMatchSelectorCompilation::CLASS_PREFIX)
                && !str_starts_with($class, CaptureEvidence::RESPONSIVE_CLASS_PREFIX)
                && !str_starts_with($class, CaptureEvidence::RESPONSIVE_COUNTERPART_CLASS_PREFIX)
                && !str_starts_with($class, ResponsiveCorrespondence::TOKEN_CLASS_PREFIX)
                && !$projections->isCurrentNavigationClass($class, $node)
                && !$projections->selectsCurrentNavigationState('.' . $class, $node)
            ));
            sort($classes);
            $role = SourceDom::role($node);
            $identity[] = array($tag, self::authorId($node), $classes, $role);
            if (in_array($tag, array('header', 'footer'), true) || in_array($role, array('banner', 'contentinfo'), true)) {
                $links = array();
                if ('a' === strtolower($source->tagName)) $links[] = array($source->getAttribute('href'), trim($source->textContent));
                foreach ($source->getElementsByTagName('a') as $link) {
                    $links[] = array($link->getAttribute('href'), trim($link->textContent));
                }
                return json_encode($identity) . json_encode(array($position, $links, SourceDom::documentVariantIdSuffix($source)));
            }
            $index = 0;
            for ($sibling = $node->previousElementSibling; $sibling instanceof DOMElement; $sibling = $sibling->previousElementSibling) {
                if ($node->tagName === $sibling->tagName) ++$index;
            }
            $position[] = $index;
        }
        return null;
    }

    /**
     * The element's own id. An unnamed captured dialog is named by a hash of
     * its contents, so the current link inside it renames it.
     */
    public static function authorId(DOMElement $node): string
    {
        $id = $node->getAttribute('id');
        return str_starts_with($id, 'blocks-engine-') ? '' : $id;
    }
}
