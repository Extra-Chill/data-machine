<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorCompoundInspector;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\SourceAttribute;

/** Proves when data predicates still have their actual source DOM subjects. */
final class SourceAttributeSubjects
{
    /** @param array<string, mixed> $parsed */
    public static function retainsDataPredicates(array $parsed, AuthorStyleAnalysis $authorStyles): bool
    {
        if (!($parsed['supported'] ?? false)) return false;
        $found = false;
        foreach ($parsed['compounds'] ?? array() as $compound) {
            $names = CssSelectorCompoundInspector::dataAttributeNames($compound);
            if (array() === $names) continue;
            // Alternative subjects require the existing general projection.
            if (array() !== ($compound['any'] ?? array())) return false;
            if (count($names) !== count(SourceAttribute::staticAttributes(array_fill_keys($names, '')))) return false;
            $found = true;
            // Enumerate prospective subjects independently of the captured data
            // value, including absent and negated states that can change later.
            $shape = $compound;
            $shape['attributes'] = array_values(array_filter($shape['attributes'] ?? array(), static fn (array $attribute): bool => !str_starts_with($attribute['name'], 'data-')));
            $shape['not'] = array();
            $subject = array_replace($parsed, array('compounds' => array($shape), 'combinators' => array()));
            $owners = 0;
            $candidates = $authorStyles->selectorCandidates($subject);
            // Candidate pools hold body descendants only. A state the body does
            // not carry yet keeps its marker projection.
            $body = $authorStyles->sourceBody();
            if (array() === array_filter($names, static fn (string $name): bool => !$body->hasAttribute($name))) $candidates[] = $body;
            foreach ($candidates as $element) {
                if (!CssSelectorMatcher::matches($element, $subject)['matches']) continue;
                ++$owners;
                if (!in_array(strtolower($element->tagName), array('html', 'body'), true)
                    && !FormControlClassifier::isExternalAssociatedLabel($element)) return false;
            }
            if (0 === $owners) return false;
        }
        return $found;
    }

    /**
     * Whether a rule scoped to a captured device document still reaches every
     * source match with its authored selector, so no subject needs a marker
     * or id binding of its own.
     *
     * The device-document root carries its gate into the output, so the gate
     * alone is no state that lowering drops. The rest of the selector must
     * read only what lowered subjects keep: their type and classes. An id
     * names one element whose saved id can change, any other attribute can be
     * dropped, and a classed subject's position or content can shift when
     * lowering adds or removes nodes.
     *
     * @param array<string, mixed> $parsed
     */
    public static function survivesDeviceGate(array $parsed): bool
    {
        $compounds = $parsed['compounds'] ?? array();
        $subject = CssSelectorCompoundInspector::rightmost($compounds);
        if (!($parsed['supported'] ?? false) || array() !== self::attributeNames($subject)) return false;
        $names = array();
        foreach ($compounds as $compound) array_push($names, ...self::attributeNames($compound));
        if (array() === $names || array() !== array_diff($names, array(CaptureEvidence::DEVICE_DOCUMENT, EngineMarker::DEVICE_SCOPE_ATTRIBUTE))) return false;
        if (array() !== ($subject['ids'] ?? array())) return false;
        if (array() === ($subject['classes'] ?? array())) return true;

        return !in_array(end($parsed['combinators']), array('+', '~'), true)
            && CssSelectorMatcher::dependsOnlyOnSubject(array('supported' => true, 'compounds' => array($subject), 'combinators' => array()));
    }

    /** @param array<string, mixed> $compound @return list<string> Attribute names the compound reads, nested selectors included. */
    private static function attributeNames(array $compound): array
    {
        $names = array_column($compound['attributes'] ?? array(), 'name');
        $nested = $compound['not'] ?? array();
        foreach (array_merge($compound['any'] ?? array(), $compound['has'] ?? array()) as $group) {
            array_push($nested, ...($group['alternatives'] ?? array()));
        }
        foreach ($nested as $selector) {
            foreach ($selector['compounds'] ?? array() as $inner) array_push($names, ...self::attributeNames($inner));
        }
        return $names;
    }
}
