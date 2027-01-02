<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;

final class BackgroundImageExtractor
{
    public function urlFromStyle(string $style): string
    {
        foreach ( CssRuleAnalyzer::declarationList($style) as [ 'name' => $name, 'value' => $value ] ) {
            if ( ! in_array($name, array( 'background', 'background-image' ), true) ) {
                continue;
            }

            if ( preg_match('/\burl\(\s*(?:(["\'])(.*?)\1|([^)]*))\s*\)/is', $value, $matches) ) {
                return $this->safeUrl((string) ('' !== ($matches[2] ?? '') ? $matches[2] : ($matches[3] ?? '')));
            }
        }

        return '';
    }

    private function safeUrl(string $value): string
    {
        $url = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        // Capture runtimes use about:blank to neutralize an unavailable
        // decorative background. It is not an image payload: materializing it
        // as core/image creates a broken-image box that the source never had.
        // A fragment may name why (`about:blank#source-failed`).
        if ( '' === $url || preg_match('/^about:blank(?:[?#]|$)|[\x00-\x1f\x7f]|javascript\s*:/i', $url) ) {
            return '';
        }

        return $url;
    }

    /**
     * @param array<string, string> $attributes
     */
    public function altFromAttributes(array $attributes): string
    {
        foreach ( array( 'aria-label', 'title' ) as $attribute ) {
            $value = trim($attributes[$attribute] ?? '');
            if ( '' !== $value ) {
                return $value;
            }
        }

        return '';
    }
}
