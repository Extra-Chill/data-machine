<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\MediaCondition;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;

/**
 * The author rules a box fold has to prove, and the widths it proves them at.
 */
final class ScreenAuthorRules
{
    /** @var list<array{authored: string, selector: string, parsed: array<string, mixed>, exact: bool, pseudo: string, declarations: array<string, string>, conditions: list<string>, relational: bool}>|null */
    private ?array $rules = null;

    public function __construct(private readonly HtmlTransformerSession $session)
    {
    }

    /**
     * Every author selector that can apply on a screen. One this matcher
     * cannot evaluate (`.card:hover .title`) is read without its states, and
     * a resting `::before` or `::after` one through its host.
     *
     * @return list<array{authored: string, selector: string, parsed: array<string, mixed>, exact: bool, pseudo: string, declarations: array<string, string>, conditions: list<string>, relational: bool}>
     */
    public function all(): array
    {
        if ( null !== $this->rules ) return $this->rules;
        $rules = array();
        foreach ( $this->session->authorStyleAnalysis()->styleRules() as $rule ) {
            $conditions = array_map(static fn (string $condition): string => trim((string) preg_replace('#/\*.*?\*/#s', '', $condition)), ArrayField::array($rule, 'conditions'));
            foreach ( $conditions as $condition ) {
                if ( preg_match('/^@media\s+(.+)$/is', $condition, $media) && ! MediaCondition::targetsScreen($media[1]) ) continue 2;
            }
            foreach ( ArrayField::array($rule, 'selectors') as $entry ) {
                $selector = trim((string) ($entry['selector'] ?? ''));
                $authored = $selector;
                $host = CssSelectorMatcher::pseudoElementHost($selector);
                $exact = true;
                if ( null !== $host ) {
                    $selector = $host['selector'];
                } elseif ( ! (CssSelectorMatcher::parse($selector)['supported'] ?? false) || StyleResolver::selectorCarriesPseudoState($selector) ) {
                    $exact = false;
                    $selector = WrapperCoalescer::widenedSelector($selector);
                }
                $rules[] = array(
                    'authored' => $authored,
                    'selector' => $selector,
                    'parsed' => CssSelectorMatcher::parse($selector),
                    'exact' => $exact,
                    'pseudo' => null === $host ? '' : $host['suffix'],
                    'declarations' => ArrayField::array($rule, 'declarations'),
                    'conditions' => array_values(array_filter($conditions)),
                    'relational' => 1 === preg_match('/[+~]|:(?!where\b|is\b|not\b|root\b)[a-z]/i', $selector),
                );
            }
        }

        return $this->rules = $rules;
    }

    /** @param list<string> $conditions */
    public static function dependOnlyOnWidth(array $conditions): bool
    {
        $feature = '\(\s*(?:(?:min|max)-width\s*:|width\s*[<>]=?)\s*[\d.]+(?:px|r?em)\s*\)';
        foreach ( $conditions as $condition ) {
            // A layer orders rules; it never switches them.
            if ( preg_match('/^@layer\b/i', trim($condition)) ) continue;
            if ( ! preg_match('/^@media\s*(?:(?:only\s+)?(?:screen|all)(?:\s+and\s*' . $feature . ')*|' . $feature . '(?:\s+and\s*' . $feature . ')*)$/i', trim($condition)) ) return false;
        }

        return true;
    }

    /**
     * Whether the selector's subject is part of a control, a shadow host or an element that
     * has focus. Widened, it reads as its host, but a box that is neither a
     * control nor focusable has no such part and never takes that state.
     */
    public static function namesControlPartOrFocus(string $authored): bool
    {
        return 1 === preg_match('/::(?!before\b|after\b|first-l)[\w-]+(?:\([^()]*\))?(?::[\w-]+(?:\((?:[^()]|\([^()]*\))*\))?)*$/i', $authored)
            || 1 === preg_match('/(?<!:):(?:focus|focus-visible|-moz-focusring|-moz-ui-invalid|disabled|enabled|checked|invalid|user-invalid|placeholder-shown|host)(?![\w-])(?::[\w-]+(?:\((?:[^()]|\([^()]*\))*\))?)*$/i', $authored);
    }

    /**
     * A width inside each range between breakpoints, and each breakpoint
     * itself, with the media query from which the sample's box applies.
     *
     * @param list<float> $breakpoints
     * @return non-empty-list<array{0: string, 1: float}>
     */
    public function widthSamples(array $breakpoints): array
    {
        // Each breakpoint is a width of its own: `max-width` still applies on
        // it and `min-width` already does.
        $samples = array( array( '', max(1.0, ($breakpoints[0] ?? 1280.0) / 2) ) );
        foreach ( $breakpoints as $index => $breakpoint ) {
            $samples[] = array( '(min-width:' . self::number($breakpoint) . 'px)', $breakpoint );
            $samples[] = array( '(min-width:' . self::number($breakpoint + 0.02) . 'px)', ($breakpoint + ($breakpoints[ $index + 1 ] ?? $breakpoint + 1000.0)) / 2 );
        }

        return $samples;
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
