<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\BackgroundImageExtractor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssBackgroundShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssPropertyName;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;

/**
 * Derives core/cover attributes and recognition gates from resolved CSS.
 */
final class CoverStyleResolver
{
    private const MAX_STYLE_BYTES = 65536;
    private const DECLARATION_CACHE_LIMIT = 32;

    /**
     * @var array<string, array<string, string>>
     */
    private array $declarationCache = array();

    /**
     * @return array<string, string>
     */
    public function declarations(string $style): array
    {
        if ( strlen($style) > self::MAX_STYLE_BYTES ) {
            return array();
        }

        if ( array_key_exists($style, $this->declarationCache) ) {
            return $this->declarationCache[ $style ];
        }

        $declarations = array();
        foreach ( CssRuleAnalyzer::declarationList($style) as [ 'name' => $name, 'value' => $value ] ) {
            $value = trim((string) preg_replace('/\s*!\s*important\s*$/i', '', $value, 1));
            if ( '' !== $name && '' !== $value && ! CssPropertyName::startsLikeNumber($name) ) {
                if ( array_key_exists($name, $declarations) ) {
                    unset($declarations[ $name ]);
                }
                $declarations[ $name ] = $value;
            }
        }

        if ( count($this->declarationCache) >= self::DECLARATION_CACHE_LIMIT ) {
            $oldest = array_key_first($this->declarationCache);
            if ( null !== $oldest ) {
                unset($this->declarationCache[ $oldest ]);
            }
        }
        $this->declarationCache[ $style ] = $declarations;

        return $declarations;
    }

    public function backgroundUrlFromStyle(string $style): string
    {
        $declaration = $this->winningBackgroundDeclaration($style);
        if ( null === $declaration || ! preg_match('/\burl\s*\(/i', $declaration['value']) ) {
            return '';
        }

        return (new BackgroundImageExtractor())->urlFromStyle(
            $declaration['name'] . ':' . $declaration['value']
        );
    }

    /** The frontmost gradient above the image, not gradients behind it. */
    public function overlayGradientFromStyle(string $style): string
    {
        $declaration = $this->winningBackgroundDeclaration($style);
        if ( null === $declaration ) {
            return '';
        }

        $layers = CssValueSplitter::splitTopLevel($declaration['value'], array( ',' ));
        $first = trim((string) ($layers[0] ?? ''));
        if ( ! preg_match('/^(?:repeating-)?(?:linear|radial|conic)-gradient\s*\(/i', $first) ) {
            return '';
        }
        foreach ( array_slice($layers, 1) as $layer ) {
            if ( preg_match('/\burl\s*\(/i', $layer) ) {
                return $first;
            }
        }

        return '';
    }

    /**
     * @return array{dimRatio:int, customOverlayColor:string}
     */
    public function dimFromStyle(string $style): array
    {
        $default = array(
            'dimRatio'           => 0,
            'customOverlayColor' => '',
        );

        $declarations = $this->declarations($style);
        $property     = null;
        foreach ( array_reverse(array_keys($declarations)) as $name ) {
            if ( in_array($name, array( 'background', 'background-image' ), true) ) {
                $property = $name;
                break;
            }
        }
        if ( null === $property ) {
            return $default;
        }

        $value    = (string) $declarations[ $property ];
        $layers   = CssValueSplitter::splitTopLevel($value, array( ',' ));
        $urlIndex = null;
        foreach ( $layers as $index => $layer ) {
            if ( preg_match('/\burl\s*\(/i', $layer) ) {
                $urlIndex = $index;
                break;
            }
        }

        if ( null === $urlIndex ) {
            return $default;
        }

        for ( $index = 0; $index < $urlIndex; ++$index ) {
            if ( ! preg_match('/^linear-gradient\s*\((.*)\)$/is', trim($layers[ $index ]), $matches) ) {
                continue;
            }

            $stops = CssValueSplitter::splitTopLevel($matches[1], array( ',' ));
            if ( 3 === count($stops) && $this->isVerticalGradientDirection($stops[0]) ) {
                array_shift($stops);
            }
            if ( 2 !== count($stops) ) {
                continue;
            }

            $first  = $this->overlayColor($stops[0]);
            $second = $this->overlayColor($stops[1]);
            if ( null === $first || $first !== $second ) {
                continue;
            }

            $dimRatio = (int) round($first['alpha'] * 100);
            if ( 0 === $dimRatio || 100 === $dimRatio ) {
                return $default;
            }

            return array(
                'dimRatio'           => $dimRatio,
                'customOverlayColor' => sprintf('#%02x%02x%02x', $first['red'], $first['green'], $first['blue']),
            );
        }

        return $default;
    }

    /**
     * @return array{minHeight:float|int, minHeightUnit:string, definite:bool}|null
     */
    public function minHeightFromStyle(string $style): ?array
    {
        $declarations = $this->declarations($style);
        $value        = array_key_exists('min-height', $declarations)
            ? $declarations['min-height']
            : (string) ($declarations['height'] ?? '');
        $value        = strtolower(trim($value));
        // Cover's numeric height control cannot represent min(). Prefer its
        // first expressible arm (usually the fluid height), using the same
        // length mapping as a plain min-height rather than a second parser.
        if ( preg_match('/^min\((.*)\)$/s', $value, $function) ) {
            foreach ( CssValueSplitter::splitTopLevel($function[1], array( ',' )) as $argument ) {
                // Only recurse into plain lengths: malformed or deeply nested
                // functions must not grow the resolver's call stack.
                if ( str_contains($argument, '(') ) {
                    continue;
                }
                $height = $this->minHeightFromStyle('min-height:' . $argument);
                if ( null !== $height ) {
                    $height['definite'] = ! array_key_exists('min-height', $declarations);
                    return $height;
                }
            }
            return null;
        }
        if ( ! preg_match('/^(\d+(?:\.\d+)?)(px|vh|rem|dvh|svh|lvh)$/', $value, $matches) ) {
            return null;
        }

        $number = str_contains($matches[1], '.') ? (float) $matches[1] : (int) $matches[1];

        return array(
            'minHeight'     => $number,
            'minHeightUnit' => $matches[2],
            'definite'      => ! array_key_exists('min-height', $declarations),
        );
    }

    /**
     * The image's focal point, or null when it is centred (core's default) or
     * not a pair of percentages.
     *
     * @return array{x:float, y:float}|null
     */
    public function focalPointFromStyle(string $style): ?array
    {
        $focus = $this->focusFromPosition($this->imagePositionFromStyle($style));

        return null === $focus || ( 0.5 === $focus['x'] && 0.5 === $focus['y'] ) ? null : $focus;
    }

    /**
     * The `object-position` that places the cover image where the background
     * painted. Unlike a focal point it also states a centred image and offsets
     * by length. Empty when the source position cannot be read.
     */
    public function objectPositionFromStyle(string $style): string
    {
        $position = $this->imagePositionFromStyle($style);
        $focus    = $this->focusFromPosition($position);
        if ( null !== $focus ) {
            return (int) round($focus['x'] * 100) . '% ' . (int) round($focus['y'] * 100) . '%';
        }

        // Three-value positions are valid for a background only.
        return in_array(count(CssValueSplitter::splitTopLevelWhitespace($position)), array( 1, 2, 4 ), true)
            ? CssValueInspector::carriableDeclarationValue($position)
            : '';
    }

    /**
     * The colour the source painted behind the image, from the later of the
     * longhand and the `background` shorthand's last layer. Empty when none.
     */
    public function backgroundColorFromStyle(string $style): string
    {
        foreach ( array_reverse($this->declarations($style)) as $name => $value ) {
            if ( 'background-color' !== $name && 'background' !== $name ) {
                continue;
            }
            $layers = CssValueSplitter::splitTopLevel($value, array( ',' ));
            foreach ( CssValueSplitter::splitTopLevelWhitespace((string) end($layers)) as $token ) {
                if ( null !== CssColor::parse($token) ) {
                    return $token;
                }
            }
            return '';
        }

        return '';
    }

    /**
     * The image layer's `background-position`, from the later of the longhand
     * and a `background` shorthand that states one. Empty when the source
     * states none, or one that cannot be read.
     */
    private function imagePositionFromStyle(string $style): string
    {
        $layer = $this->imageLayerIndex($style);
        foreach ( array_reverse($this->declarations($style)) as $name => $value ) {
            if ( in_array($name, array( 'background-position-x', 'background-position-y' ), true) ) {
                return '';
            }
            if ( 'background-position' !== $name && 'background' !== $name ) {
                continue;
            }
            $positions = 'background' === $name
                ? (string) (CssBackgroundShorthand::geometry($value)['background-position'] ?? '')
                : $value;
            // Position lists repeat across all background layers, not just urls.
            // Use the same image index as background-attachment before interpreting
            // the selected position with the existing single-value mapping.
            $positions = CssValueSplitter::splitTopLevel(strtolower(trim($positions)), array( ',' ));
            $position  = trim($positions[ $layer % max(1, count($positions)) ] ?? '');
            if ( 'background' === $name ) {
                // The initial position stands in for one the layer omits.
                $layers = CssValueSplitter::splitTopLevel($value, array( ',' ));
                if ( '' === $position || ( '0% 0%' === $position && ! in_array('0%', CssValueSplitter::splitTopLevelWhitespace((string) ($layers[ $layer ] ?? '')), true) ) ) {
                    continue;
                }
            }

            return $position;
        }

        return '';
    }

    /**
     * @return array{x:float, y:float}|null
     */
    private function focusFromPosition(string $value): ?array
    {
        $parts = CssValueSplitter::splitTopLevelWhitespace($value);
        if ( count($parts) < 1 || count($parts) > 2 ) {
            return null;
        }

        $horizontalKeywords = array(
            'left'   => 0.0,
            'center' => 0.5,
            'right'  => 1.0,
        );
        $verticalKeywords = array(
            'top'    => 0.0,
            'center' => 0.5,
            'bottom' => 1.0,
        );

        if ( 1 === count($parts) ) {
            $x = $this->positionValue($parts[0], $horizontalKeywords);
            $y = 0.5;
            if ( null === $x ) {
                $x = 0.5;
                $y = $this->positionValue($parts[0], $verticalKeywords);
            }
        } else {
            $x = $this->positionValue($parts[0], $horizontalKeywords);
            $y = $this->positionValue($parts[1], $verticalKeywords);
            if ( null === $x || null === $y ) {
                $x = $this->positionValue($parts[1], $horizontalKeywords);
                $y = $this->positionValue($parts[0], $verticalKeywords);
            }
        }
        if ( null === $x || null === $y ) {
            return null;
        }

        return array(
            'x' => $x,
            'y' => $y,
        );
    }

    public function meetsHeroSizeGate(string $style): bool
    {
        $declarations = $this->declarations($style);
        foreach ( array_reverse(array_keys($declarations)) as $name ) {
            if ( 'background-size' === $name ) {
                $size = strtolower(trim((string) $declarations[ $name ]));
                foreach ( CssValueSplitter::splitTopLevel($size, array( ',' )) as $layerSize ) {
                    if ( array( 'cover' ) === CssValueSplitter::splitTopLevelWhitespace($layerSize) ) {
                        return true;
                    }
                }
                break;
            }

            if ( 'background' === $name ) {
                $background = (string) $declarations[ $name ];
                foreach ( CssValueSplitter::splitTopLevel($background, array( ',' )) as $layer ) {
                    $slashParts = CssValueSplitter::splitTopLevel($layer, array( '/' ));
                    foreach ( array_slice($slashParts, 1) as $sizeAndRepeat ) {
                        $tokens = CssValueSplitter::splitTopLevelWhitespace(strtolower($sizeAndRepeat));
                        if ( 'cover' === ($tokens[0] ?? '') ) {
                            return true;
                        }
                    }
                }
                break;
            }
        }

        $minHeight = $this->minHeightFromStyle($style);
        if ( null === $minHeight ) {
            return false;
        }

        $thresholds = array(
            'px'  => 200,
            'vh'  => 30,
            'rem' => 12.5,
            'dvh' => 30,
            'svh' => 30,
            'lvh' => 30,
        );

        return $minHeight['minHeight'] >= $thresholds[ $minHeight['minHeightUnit'] ];
    }

    /**
     * Whether the image layer stays fixed to the viewport
     * (`background-attachment:fixed`), which core/cover expresses as parallax.
     * The later of the longhand and the shorthand wins.
     */
    public function hasFixedBackgroundAttachment(string $style): bool
    {
        $declarations = $this->declarations($style);
        foreach ( array_reverse(array_keys($declarations)) as $name ) {
            if ( 'background-attachment' !== $name && 'background' !== $name ) {
                continue;
            }
            $layers = CssValueSplitter::splitTopLevel(CssValueInspector::declared($declarations, $name), array( ',' ));
            if ( 'background' === $name ) {
                $layers = array_values(array_filter($layers, static fn (string $layer): bool => 1 === preg_match('/\burl\s*\(/i', $layer)));
                return in_array('fixed', CssValueSplitter::splitTopLevelWhitespace((string) ($layers[0] ?? '')), true);
            }
            // Longhand values repeat across the image layers in order.
            $layer = $layers[ $this->imageLayerIndex($style) % max(1, count($layers)) ] ?? '';
            return 'fixed' === trim($layer);
        }

        return false;
    }

    private function imageLayerIndex(string $style): int
    {
        $declaration = $this->winningBackgroundDeclaration($style);
        foreach ( CssValueSplitter::splitTopLevel((string) ($declaration['value'] ?? ''), array( ',' )) as $index => $layer ) {
            if ( preg_match('/\burl\s*\(/i', $layer) ) {
                return $index;
            }
        }

        return 0;
    }

    public function hasRepeatingBackground(string $style): bool
    {
        $declarations = $this->declarations($style);
        foreach ( array( 'background-repeat', 'background' ) as $property ) {
            $value           = strtolower(trim((string) ($declarations[ $property ] ?? '')));
            $repeatingTokens = array( 'repeat', 'repeat-x', 'repeat-y' );
            if ( 'background' === $property ) {
                $repeatingTokens[] = 'round';
                $repeatingTokens[] = 'space';
            }
            foreach ( CssValueSplitter::splitTopLevel($value, array( ',' )) as $layer ) {
                $tokens = CssValueSplitter::splitTopLevelWhitespace($layer);
                foreach ( $tokens as $token ) {
                    if ( in_array($token, $repeatingTokens, true) ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @return array{name:string, value:string}|null
     */
    private function winningBackgroundDeclaration(string $style): ?array
    {
        $declarations = $this->declarations($style);
        foreach ( array_reverse(array_keys($declarations)) as $name ) {
            if ( in_array($name, array( 'background', 'background-image' ), true) ) {
                return array(
                    'name'  => $name,
                    'value' => (string) $declarations[ $name ],
                );
            }
        }

        return null;
    }

    /**
     * @return array{red:int, green:int, blue:int, alpha:float}|null
     */
    private function overlayColor(string $literal): ?array
    {
        $literal = strtolower(trim($literal));
        $parts   = CssValueSplitter::splitTopLevelWhitespace($literal);
        if ( count($parts) < 1 || count($parts) > 3 ) {
            return null;
        }

        $color = (string) array_shift($parts);
        foreach ( $parts as $position ) {
            if ( ! $this->isGradientStopPosition($position) ) {
                return null;
            }
        }

        if ( preg_match('/^#([0-9a-f]{4}|[0-9a-f]{8})$/', $color, $matches) ) {
            $hex = $matches[1];
            if ( 4 === strlen($hex) ) {
                $red   = hexdec(str_repeat($hex[0], 2));
                $green = hexdec(str_repeat($hex[1], 2));
                $blue  = hexdec(str_repeat($hex[2], 2));
                $alpha = hexdec(str_repeat($hex[3], 2)) / 255;
            } else {
                $red   = hexdec(substr($hex, 0, 2));
                $green = hexdec(substr($hex, 2, 2));
                $blue  = hexdec(substr($hex, 4, 2));
                $alpha = hexdec(substr($hex, 6, 2)) / 255;
            }

            if ( $alpha >= 1 ) {
                return null;
            }

            return array(
                'red'   => $red,
                'green' => $green,
                'blue'  => $blue,
                'alpha' => $alpha,
            );
        }

        if (
            ! preg_match('/^rgba\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*((?:0(?:\.\d+)?|1(?:\.0+)?|\.\d+))\s*\)$/', $color, $matches)
            && ! preg_match('/^rgba?\(\s*(\d{1,3})\s+(\d{1,3})\s+(\d{1,3})\s*\/\s*((?:0(?:\.\d+)?|1(?:\.0+)?|\.\d+))\s*\)$/', $color, $matches)
        ) {
            return null;
        }

        $red   = (int) $matches[1];
        $green = (int) $matches[2];
        $blue  = (int) $matches[3];
        $alpha = (float) $matches[4];
        if ( $red > 255 || $green > 255 || $blue > 255 || $alpha >= 1 ) {
            return null;
        }

        return array(
            'red'   => $red,
            'green' => $green,
            'blue'  => $blue,
            'alpha' => $alpha,
        );
    }

    private function isVerticalGradientDirection(string $value): bool
    {
        return (bool) preg_match('/^(?:0deg|180deg|to\s+(?:top|bottom))$/i', trim($value));
    }

    private function isGradientStopPosition(string $value): bool
    {
        return (bool) preg_match(
            '/^(?:-?(?:\d+(?:\.\d+)?|\.\d+)(?:%|[a-z]+)?|(?:calc|min|max|clamp|var)\(.*\))$/is',
            trim($value)
        );
    }

    /**
     * @param array<string, float> $keywords
     */
    private function positionValue(string $value, array $keywords): ?float
    {
        if ( array_key_exists($value, $keywords) ) {
            return $keywords[ $value ];
        }

        if ( in_array($value, array( '0', '0px' ), true) ) {
            return 0.0;
        }

        if ( ! preg_match('/^(-?(?:\d+(?:\.\d+)?|\.\d+))%$/', $value, $matches) ) {
            return null;
        }

        return max(0.0, min(1.0, (float) $matches[1] / 100));
    }
}
