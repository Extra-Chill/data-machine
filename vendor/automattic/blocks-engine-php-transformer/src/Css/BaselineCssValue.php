<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

/**
 * Whether every supported browser accepts a property's value at parse time.
 *
 * A browser drops a declaration it cannot parse and keeps an earlier one
 * instead (`background:#123;background:color-mix(…)`), so a later declaration
 * only stands in for an earlier one when it cannot be dropped. This reads the
 * long-settled grammar alone; anything else is not known to be accepted. A
 * property a browser does not support is no exception: it drops both.
 */
final class BaselineCssValue
{
    private const NUMBER = '(?:\d+(?:\.\d+)?|\.\d+)';
    private const LENGTH = '(?:0|' . self::NUMBER . '(?:px|em|rem|%|pt|vw|vh))';
    private const SIGNED = '(?:-?' . self::LENGTH . ')';
    private const COLOR = '(?:#[0-9a-f]{3}|#[0-9a-f]{6}|rgba?\(\s*\d+\s*,\s*\d+\s*,\s*\d+\s*(?:,\s*' . self::NUMBER . '\s*)?\)|transparent|currentcolor|white|black)';
    private const LINE = '(?:none|0|(?:0|' . self::NUMBER . 'px)\s+(?:solid|dashed|dotted|double|none)(?:\s+' . self::COLOR . ')?)';
    private const SHADOW = '(?:(?:inset\s+)?' . self::SIGNED . '\s+' . self::SIGNED . '(?:\s+' . self::LENGTH . '(?:\s+' . self::SIGNED . ')?)?(?:\s+' . self::COLOR . ')?)';

    /** Property names (as a pattern) and the values each always accepts. */
    private const GRAMMAR = array(
        'margin'                                                                => '(?:auto|' . self::SIGNED . ')(?:\s+(?:auto|' . self::SIGNED . ')){0,3}',
        'margin-(?:top|right|bottom|left)|top|right|bottom|left'                => 'auto|' . self::SIGNED,
        'padding|border-radius'                                                 => self::LENGTH . '(?:\s+' . self::LENGTH . '){0,3}',
        'padding-(?:top|right|bottom|left)|font-size'                           => self::LENGTH,
        'border-(?:top|bottom)-(?:left|right)-radius|(?:row-|column-)?gap'      => self::LENGTH,
        'width|height|min-width|min-height'                                     => 'auto|' . self::LENGTH,
        'max-width|max-height'                                                  => 'none|' . self::LENGTH,
        'color|(?:background|border(?:-(?:top|right|bottom|left))?)-color'      => self::COLOR,
        'background'                                                            => 'none|' . self::COLOR,
        'border(?:-(?:top|right|bottom|left))?'                                 => self::LINE,
        'box-shadow'                                                            => 'none|' . self::SHADOW . '(?:\s*,\s*' . self::SHADOW . ')*',
        'display'                                                               => 'none|block|inline|inline-block',
        'position'                                                              => 'static|relative|absolute|fixed',
        'overflow'                                                              => 'visible|hidden|scroll|auto',
        'visibility'                                                            => 'visible|hidden',
        'text-align'                                                            => 'left|right|center|justify',
        'text-transform'                                                        => 'none|uppercase|lowercase|capitalize',
        'white-space'                                                           => 'normal|nowrap|pre',
        'font-weight'                                                           => 'normal|bold|[1-9]00',
        'font-style'                                                            => 'normal|italic',
        'line-height'                                                           => 'normal|' . self::NUMBER . '|' . self::LENGTH,
        'letter-spacing'                                                        => 'normal|-?(?:0|' . self::NUMBER . '(?:px|em|rem))',
        'opacity'                                                               => self::NUMBER,
        'z-index'                                                               => 'auto|-?\d+',
        'transform'                                                             => 'none|scale\(\s*-?' . self::NUMBER . '\s*\)',
    );

    public static function accepts(string $property, string $value): bool
    {
        foreach ( self::GRAMMAR as $properties => $values ) {
            if ( 1 === preg_match('/^(?:' . $properties . ')$/D', $property) ) {
                return 1 === preg_match('/^(?:' . $values . ')$/iD', $value);
            }
        }
        return false;
    }
}
