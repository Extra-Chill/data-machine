<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformerAnalysisCache;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\TextLeafElementConverter;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\InlineBodyStyle;

/** Composes source stylesheet payloads into presentation and selector analyses. */
final class StylesheetAnalysisComposer
{
    private const MAX_SEPARATE_PRESENTATION_PAYLOADS = 16;

    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly HtmlTransformerAnalysisCache $analysisCache
    ) {}

    public function combinedAuthorStylesheet(string $html, string $staticCss): string
    {
        $cssParts = array();
        foreach ( StyleTagScanner::scan($html) as $style ) {
            if ( ! StyleTagScanner::isCssType(StyleTagScanner::attribute($style['attributes'], 'type')) ) {
                continue;
            }
            $styleBlock = trim(html_entity_decode($style['content'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ( '' !== $styleBlock ) {
                $cssParts[] = CssSyntaxScanner::closedAtEnd($styleBlock);
            }
        }
        $staticCss = trim($staticCss);
        if ( '' !== $staticCss ) {
            $cssParts[] = CssSyntaxScanner::closedAtEnd($staticCss);
        }
        // An inline style on <body> never reaches the stylesheet pipeline, so
        // its spacing and custom properties would be lost. Append the carried
        // declarations last so they keep the precedence inline
        // style had over the document's own body rules.
        $inlineBody = InlineBodyStyle::rule($html);
        if ( '' !== $inlineBody ) {
            $cssParts[] = $inlineBody;
        }
        return trim(implode("\n\n", $cssParts));
    }

    /**
     * The document's stylesheets in cascade order, each with the captured
     * devices it is limited to.
     *
     * @param array<string, mixed> $options
     * @return list<array{content: string, capture_devices: list<string>}>
     */
    public function stylesheetPayloads(string $html, string $staticCss, array $options): array
    {
        $staticPayloads = $this->staticStylesheetPayloads($staticCss, $options);
        // Artifact compilation supplies every stylesheet occurrence, including
        // inline styles, in document order through stylesheet_payloads.
        $inlinePayloads = is_array($options['stylesheet_payloads'] ?? null)
            ? array()
            : $this->inlineStylesheetPayloads($html);
        // CSS error recovery ends at each sheet's EOF, never at the end of
        // the document-wide stream used by presentation and marker analysis.
        $sheets = array_merge($staticPayloads, $inlinePayloads);
        $payloads = array_map(CssSyntaxScanner::closedAtEnd(...), array_column($sheets, 'content'));
        $devices = array_column($sheets, 'capture_devices');
        $sitePruner = $options['site_selector_pruner'] ?? null;
        if ($sitePruner instanceof \Automattic\BlocksEngine\PhpTransformer\Css\UnreachableSelectorPruner && $this->hasSafeStylesheetBoundaries($payloads)) {
            $payloads = array_map(static fn (string $css): string => $sitePruner->prune($css, true), $payloads);
        }

        // Presentation analysis only consumes CSS order, not source identities.
        // One safe stream per run of sheets for the same devices prevents a
        // large shared stylesheet set from exceeding the bounded per-payload
        // analysis budget on every staged page.
        $combine = count($payloads) > self::MAX_SEPARATE_PRESENTATION_PAYLOADS && $this->hasSafeStylesheetBoundaries($payloads);
        $streams = array();
        foreach ( $payloads as $index => $payload ) {
            $payload = trim($payload);
            if ( '' === $payload ) {
                continue;
            }
            $last = array_key_last($streams);
            if ( $combine && null !== $last && $streams[$last]['capture_devices'] === $devices[$index] ) {
                $streams[$last]['content'] .= "\n" . $payload;
                continue;
            }
            $streams[] = array( 'content' => $payload, 'capture_devices' => $devices[$index] );
        }
        return $streams;
    }

    /** @return list<array{content: string, source_path: string, source_hash: string}> */
    public function authorStylesheetPayloads(string $html, string $staticCss, AuthorStyleAnalysis $authorStyles): array
    {
        if ( array() !== $authorStyles->stylesheetAssets() ) {
            $payloads = array_values(array_filter($authorStyles->stylesheetAssets(), static fn (array $asset): bool => '' !== trim($asset['content'])));
            return array_map(static fn (array $asset): array => array('content' => CssSyntaxScanner::closedAtEnd($asset['content']), 'source_path' => $asset['source_path'], 'source_hash' => $asset['source_hash'], 'capture_only' => ! empty($asset['capture_only']), 'capture_devices' => $asset['capture_devices'] ?? array(), 'media' => $asset['media']), $payloads);
        }

        $payloads = array();
        // This order intentionally differs from presentation analysis and matches
        // combinedAuthorStylesheet(), which emits inline CSS first.
        foreach ( array_merge(array_column($this->inlineStylesheetPayloads($html), 'content'), array($staticCss)) as $payload ) {
            $payload = trim(html_entity_decode($payload, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ( '' !== $payload ) {
                $payloads[] = CssSyntaxScanner::closedAtEnd($payload);
            }
        }

        return array_map(static fn (string $content): array => array('content' => $content, 'source_path' => 'inline-style', 'source_hash' => hash('sha256', $content)), $payloads);
    }

    /** @param list<string|array{content: string, capture_devices: list<string>}> $payloads @return array{static: array, conditional: array, navigation_state: array, reveal_state: array, image_shape: array, pseudo: array, cascaded_values: array, custom_properties: array} */
    public function composedStyleAnalysis(array $payloads): array
    {
        $composed = array('static' => array(), 'conditional' => array(), 'navigation_state' => array(), 'reveal_state' => array(), 'image_shape' => array(), 'pseudo' => array(), 'cascaded_values' => array(), 'state_custom_property_readers' => array(), 'custom_properties' => array(), 'layer_names' => array());
        $layers = array();
        $nextCascadeOrder = 0;
        foreach ( $payloads as $sheet ) {
            [ 'content' => $payload, 'capture_devices' => $devices ] = is_string($sheet) ? array( 'content' => $sheet, 'capture_devices' => array() ) : $sheet;
            $key = hash('sha256', $payload);
            $analysis = $this->analysisCache->style($key);
            if ( null === $analysis ) {
                ++$this->analysisCache->styleBuilds;
                $ruleCss = trim($payload);
                $ruleCss = preg_replace('@/\*.*?\*/@s', '', $ruleCss) ?? $ruleCss;
                $style = $this->styleResolver->stylesheetRuleAnalyzer()->stylesheetAnalysis($ruleCss);
                $analysis = array(
                    'static' => $style['static'],
                    'conditional' => $style['conditional'],
                    'navigation_state' => $style['navigation_state'],
                    'reveal_state' => $style['reveal_state'],
                    'image_shape' => $style['image_shape'],
                    'pseudo' => $style['pseudo'],
                    'cascaded_values' => $style['cascaded_values'],
                    'state_custom_property_readers' => $style['state_custom_property_readers'] ?? array(),
                    'layer_names' => $style['layer_names'],
                    'custom_properties' => $this->cssCustomPropertyAnalysis($payload),
                );
                $this->analysisCache->rememberStyle($key, $analysis);
            } else {
                ++$this->analysisCache->styleHits;
            }
            if ( array() !== $devices ) {
                foreach ( array('static', 'conditional', 'navigation_state', 'reveal_state', 'image_shape', 'pseudo', 'cascaded_values', 'state_custom_property_readers') as $part ) {
                    $analysis[$part] = array_map(static fn (array $rule): array => $rule + array( 'capture_devices' => $devices ), $analysis[$part]);
                }
            }
            foreach ( array('navigation_state', 'reveal_state', 'pseudo', 'cascaded_values', 'state_custom_property_readers') as $part ) {
                $composed[$part] = array_merge($composed[$part], $analysis[$part] ?? array());
            }
            $batch = array_merge($analysis['static'], $analysis['conditional']);
            usort($batch, static fn (array $left, array $right): int => ($left['cascadeOrder'] ?? 0) <=> ($right['cascadeOrder'] ?? 0));
            foreach ($batch as $rule) {
                $rule['cascadeOrder'] = $nextCascadeOrder++;
                if (isset($rule['conditions'])) {
                    $composed['conditional'][] = $rule;
                } else {
                    $composed['static'][] = $rule;
                }
            }
            foreach ($analysis['layer_names'] ?? array() as $layer) {
                $layers[$layer] ??= count($layers);
                $composed['layer_names'][$layer] = true;
            }
            foreach ( $analysis['image_shape'] as $rule ) {
                $rule['order'] = count($composed['image_shape']);
                if (null !== ($rule['layer'] ?? null)) $rule['layer'] = $layers[$rule['layer']];
                $composed['image_shape'][] = $rule;
            }
            $composed['custom_properties'] = array_merge($composed['custom_properties'], $analysis['custom_properties']);
        }

        $composed['layer_names'] = array_keys($composed['layer_names']);

        return $composed;
    }

    /** @param list<array{content: string, source_path: string, source_hash: string, media?: string}> $payloads @return array{source_tags: array<string, bool>, rules: list<array<string, mixed>>} */
    public function composedAuthorSelectorAnalysis(array $payloads, ?\Automattic\BlocksEngine\PhpTransformer\Css\UnreachableSelectorPruner $sitePruner = null): array
    {
        $composed = array('source_tags' => array(), 'rules' => array());
        foreach ( $payloads as $payload ) {
            // Keep authored hashes for provenance, but never parse or match
            // arms that whole-site evidence proves unreachable. ID ancestry
            // remains available for route reconciliation.
            $payload['content'] = $sitePruner?->prune($payload['content'], true) ?? $payload['content'];
            $key = hash('sha256', $payload['content']);
            $analysis = $this->analysisCache->authorSelectors($key);
            if ( null === $analysis ) {
                ++$this->analysisCache->authorSelectorBuilds;
                $analysis = $this->authorSelectorAnalysis($payload['content']);
                ++$this->analysisCache->authorStyleRuleBuilds;
                $this->analysisCache->rememberAuthorSelectors($key, $analysis);
            } else {
                ++$this->analysisCache->authorSelectorHits;
            }
            $composed['source_tags'] += $analysis['source_tags'];
            // A sheet's own `media` limits its rules as an `@media` around them does.
            $media = trim((string) ($payload['media'] ?? ''));
            $sheetConditions = in_array(strtolower($media), array('', 'all'), true) ? array() : array('@media ' . $media);
            foreach ( $analysis['rules'] as $rule ) {
                if ( array() !== $sheetConditions ) $rule['conditions'] = array_merge($sheetConditions, $rule['conditions'] ?? array());
                $rule['order'] = count($composed['rules']);
                $rule['source_path'] = $payload['source_path'];
                $rule['source_hash'] = $payload['source_hash'];
                $rule['capture_only'] = ! empty($payload['capture_only']);
                $rule['capture_devices'] = $payload['capture_devices'] ?? array();
                $composed['rules'][] = $rule;
            }
        }

        return $composed;
    }

    /** @param array<string, mixed> $options @return list<array{path: string, source_path: string, content: string, source_hash: string, media: string, cascade_content?: string}> */
    public function authorStylesheetAssetsFromOptions(array $options): array
    {
        if ( ! is_array($options['author_stylesheet_assets'] ?? null) ) {
            return array();
        }
        // Keep source bytes intact for provenance, diagnostics and asset rewriting.
        // EOF recovery belongs to the analysis payloads, not the source assets.
        $assets = array();
        foreach ( $options['author_stylesheet_assets'] as $asset ) {
            if ( ! is_array($asset) || ! is_string($asset['path'] ?? null) || '' === $asset['path'] || ! is_string($asset['content'] ?? null) ) {
                continue;
            }
            $assets[] = array( 'path' => $asset['path'], 'source_path' => is_string($asset['source_path'] ?? null) ? $asset['source_path'] : $asset['path'], 'content' => $asset['content'], 'source_hash' => is_string($asset['source_hash'] ?? null) ? $asset['source_hash'] : hash('sha256', $asset['content']), 'media' => ArrayField::string($asset, 'media') );
            if (isset($asset['stylesheet_activation'])) $assets[array_key_last($assets)]['stylesheet_activation'] = $asset['stylesheet_activation'];
            if ( ! empty($asset['capture_only']) ) $assets[array_key_last($assets)]['capture_only'] = true;
            if ( is_array($asset['capture_devices'] ?? null) ) $assets[array_key_last($assets)]['capture_devices'] = $asset['capture_devices'];
            if ( is_string($asset['cascade_content'] ?? null) ) $assets[array_key_last($assets)]['cascade_content'] = $asset['cascade_content'];
        }
        return $assets;
    }

    /** @return list<array{path: string, source_path: string, content: string, source_hash: string, media: string, type: string}> */
    public function inlineAuthorStylesheetAssets(string $html): array
    {
        $assets = array();
        foreach ( StyleTagScanner::scan($html) as $index => $style ) {
            $type = StyleTagScanner::attribute($style['attributes'], 'type');
            $content = trim(html_entity_decode($style['content'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ( '' === $content || ! StyleTagScanner::isCssType($type) ) {
                continue;
            }
            $assets[] = array(
                'path' => 'inline-style-' . ($index + 1) . '.css',
                'source_path' => 'inline-style',
                'content' => $content,
                'source_hash' => hash('sha256', $content),
                'media' => StyleTagScanner::authorMedia($style['attributes']),
                'type' => $type,
                'capture_only' => StyleTagScanner::isCaptureOnly($style['attributes']),
                'capture_devices' => StyleTagScanner::captureDevices($style['attributes']),
            );
        }

        return $assets;
    }

    /** @param array<string, mixed> $options @return list<array{content: string, capture_devices: list<string>}> */
    private function staticStylesheetPayloads(string $staticCss, array $options): array
    {
        if ( ! is_array($options['stylesheet_payloads'] ?? null) ) {
            return array(array( 'content' => $staticCss, 'capture_devices' => array() ));
        }
        $payloads = array();
        foreach ( $options['stylesheet_payloads'] as $payload ) {
            if ( is_array($payload) && is_string($payload['content'] ?? null) ) {
                $content = CssSyntaxScanner::closedAtEnd($payload['content']);
                $media = is_string($payload['media'] ?? null) ? trim($payload['media']) : '';
                // A link/style media attribute scopes the entire stylesheet.
                // Preserve that scope for presentation analysis just as emitted
                // stylesheet assets preserve it for browser rendering.
                // `media="all"` matches every medium, so it gates nothing.
                $payloads[] = array(
                    'content' => '' === $media || 'all' === strtolower($media) ? $content : '@media ' . $media . '{' . $content . '}',
                    'capture_devices' => is_array($payload['capture_devices'] ?? null) ? $payload['capture_devices'] : array(),
                );
            }
        }

        return array() === $payloads ? array(array( 'content' => $staticCss, 'capture_devices' => array() )) : $payloads;
    }

    /** @return list<array{content: string, capture_devices: list<string>}> */
    private function inlineStylesheetPayloads(string $html): array
    {
        return array_values(array_map(
            static fn (array $style): array => array( 'content' => trim($style['content']), 'capture_devices' => StyleTagScanner::captureDevices($style['attributes']) ),
            array_filter(
                StyleTagScanner::scan($html),
                static fn (array $style): bool => StyleTagScanner::isCssType(StyleTagScanner::attribute($style['attributes'], 'type'))
            )
        ));
    }

    /** @param list<string> $payloads */
    private function hasSafeStylesheetBoundaries(array $payloads): bool
    {
        foreach ( $payloads as $payload ) {
            // Shared stylesheets repeat on every page of a site compile.
            $safe = $this->analysisCache->safeStylesheetBoundaries[hash('xxh128', $payload)] ??= self::hasSafeBoundaries($payload);
            if ( ! $safe ) {
                return false;
            }
        }

        return true;
    }

    /** Whether a stylesheet closes every comment, string and block it opens. */
    private static function hasSafeBoundaries(string $payload): bool
    {
        $depth = 0;
        $length = strlen($payload);
        for ( $index = 0; ($index += strcspn($payload, '/"\'{}', $index)) < $length; ++$index ) {
            $character = $payload[$index];
            if ( '/' === $character ) {
                if ( '*' !== ($payload[$index + 1] ?? '') ) {
                    continue;
                }
                $end = strpos($payload, '*/', $index + 2);
                if ( false === $end ) {
                    return false;
                }
                $index = $end + 1;
            } elseif ( '{' === $character ) {
                ++$depth;
            } elseif ( '}' === $character ) {
                if ( --$depth < 0 ) {
                    return false;
                }
            } else {
                do {
                    ++$index;
                    $index += strcspn($payload, '\\' . $character, $index);
                    // An escape takes the next byte with it.
                    $escape = '\\' === ($payload[$index] ?? '');
                    $index += $escape ? 1 : 0;
                } while ( $escape );
                if ( $index >= $length ) {
                    return false;
                }
            }
        }
        return 0 === $depth;
    }

    /**
     * Document-wide custom properties: those `:root`/`html` declares. Tokens
     * scoped to any other selector resolve through the element's ancestry in
     * the cascade, never as global values, so a token one breakpoint or one
     * component defines cannot leak into another.
     *
     * @return array<string, string>
     */
    private function cssCustomPropertyAnalysis(string $css): array
    {
        $root = array();
        (new CssStylesheetTransformer())->transform($css, static function (string $prelude, string $body, array $conditions = array()) use (&$root): string {
            $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
            if ( null === $selectors || ! array_filter($selectors, static function (string $selector): bool {
                $selector = preg_replace('/\/\*.*?\*\//s', '', $selector) ?? $selector;
                return in_array(strtolower(trim($selector)), array(':root', 'html'), true);
            }) ) {
                return $prelude;
            }
            // A token redefined for another output medium is not the value the
            // rendered page resolves. Screen conversion must not adopt a print
            // palette just because its `:root` block appears later.
            foreach ( $conditions as $condition ) {
                if ( preg_match('/@media\b[^{]*\b(?:print|speech)\b/i', (string) $condition) ) {
                    return $prelude;
                }
            }
            foreach ( CssRuleAnalyzer::customProperties($body) as $declaration ) {
                $root[ $declaration['name'] ] = $declaration['value'];
            }

            return $prelude;
        });
        return $root;
    }

    /** @return array{source_tags: array<string, bool>, rules: list<array<string, mixed>>} */
    private function authorSelectorAnalysis(string $css): array
    {
        $sourceTags = array();
        $rules = array();
        (new CssStylesheetTransformer())->transform($css, function (string $prelude, string $body, array $conditions) use (&$sourceTags, &$rules): string {
            $ruleSelectors = array();
            foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
                $parsed = CssSelectorMatcher::parse($selector);
                $directSelector = preg_replace('/::[a-z-]+(?:\([^)]*\))?$/i', '', trim($selector)) ?? $selector;
                $ruleSelectors[] = array('selector' => $selector, 'parsed' => $parsed, 'direct_child_parsed' => CssSelectorMatcher::parse($directSelector));
                foreach ( CssSelectorMatcher::functionalTypeSpans($selector) as $typeSpan ) {
                    $tagName = strtolower($typeSpan['name']);
                    if ( ($typeSpan['negated'] ?? false) && in_array($tagName, array('input', 'button', 'select', 'textarea'), true) ) {
                        $sourceTags[$tagName] = true;
                    }
                }
                foreach ( $parsed['type_spans'] ?? array() as $typeSpan ) {
                    $tagName = strtolower($typeSpan['name']);
                    // A hyphenated name is a custom element only when it can name an
                    // HTML element; CSS also accepts idents like `--sxs` that no element has.
                    // Text leaves lowered to a different tag need the same source
                    // identity carrier as structural lowering. This keeps the full
                    // authored cascade (including conditional rules), not a snapshot.
                    if ( in_array($tagName, array('div', 'dl', 'fieldset', 'figcaption', 'figure', 'form', 'label', 'legend', 'li', 'mark', 'nav', 'p'), true) || in_array($tagName, TextLeafElementConverter::LOWERED_TAGS, true) || ( str_contains($tagName, '-') && EngineMarker::isDeclaredKind('source-' . $tagName) ) ) {
                        $sourceTags[$tagName] = true;
                    }
                }
            }
            if ( array() !== $ruleSelectors ) {
                $rule = array('order' => count($rules), 'declarations' => SourceDeclarations::parse($body), 'selectors' => $ruleSelectors);
                if ( array() !== $conditions ) {
                    $rule['conditions'] = $conditions;
                }
                // The parsed declarations name physical sides as left-to-right text places them.
                if ( str_contains(strtolower($body), 'padding-inline') ) {
                    $rule['flow_relative_padding'] = true;
                }
                $rules[] = $rule;
            }

            return $prelude;
        });

        return array('source_tags' => $sourceTags, 'rules' => $rules);
    }
}
