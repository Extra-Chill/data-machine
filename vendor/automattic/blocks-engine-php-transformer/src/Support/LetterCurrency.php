<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use WeakMap;

/**
 * Prices whose currency is written in letters: `R 3 499,00`, `249 kr`, `CHF 80`.
 *
 * Letters beside a number are weaker evidence than a currency sign, so they
 * count only in a document whose cards repeat them: two sibling cards of one
 * kind, each with a photo, show the same currency letters and an amount in the
 * same place. A page about one product has no such cards; there the letters
 * count when that price shares a box with the page's only h1 and a button.
 */
final class LetterCurrency
{
    /** Currency letters and the one currency they name, or '' when several share them. */
    private const SYMBOLS = array(
        'R' => 'ZAR', 'Rp' => 'IDR', 'RM' => 'MYR', 'Rs' => '', 'Rs.' => '', 'KSh' => 'KES', 'Fr.' => 'CHF', 'SFr.' => 'CHF',
        'kr' => '', 'kr.' => 'DKK', 'zł' => 'PLN', 'Kč' => 'CZK', 'Ft' => 'HUF', 'lei' => 'RON', 'лв' => 'BGN', 'лв.' => 'BGN', 'руб.' => 'RUB', 'S/' => 'PEN',
    );

    private const CODES = 'AED ARS AUD BGN BHD BRL CAD CHF CLP CNY COP CZK DKK EGP EUR GBP GHS HKD HUF IDR ILS INR ISK JOD JPY KES KRW KWD MAD MXN MYR NGN NOK NZD OMR PEN PHP PKR PLN QAR RON RSD RUB SAR SEK SGD THB TND TRY TWD UAH USD UYU VND ZAR';

    private const AMOUNT = '\d{1,3}(?:[.,\s\x{a0}\x{202f}]?\d{3})*(?:[.,]\d{1,2})?(?:,-|:-)?';

    /** Levels between a price and the card that holds it. */
    private const CARD_DEPTH = 8;

    /** @var WeakMap<DOMDocument, list<string>>|null */
    private static ?WeakMap $documents = null;

    private static ?string $pattern = null;

    /** The currency code the document's letters name, or null when they name none or several. */
    public static function code(DOMNode $context): ?string
    {
        $codes = array_unique(array_map(static fn (string $letters): string => self::SYMBOLS[$letters] ?? $letters, self::lettersIn($context)));

        return 1 === count($codes) && '' !== $codes[0] ? $codes[0] : null;
    }

    /** The text with the document's currency letters written as the generic currency sign. */
    public static function asSign(string $text, ?DOMNode $context): string
    {
        $letters = null === $context || 1 !== preg_match('/\d/', $text) ? array() : self::lettersIn($context);
        if ( array() === $letters ) {
            return $text;
        }
        $names = implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), $letters));

        return preg_replace(
            array( '/(?<![\p{L}\p{N}])(?:' . $names . ')(?=[\s\x{a0}\x{202f}]?\d)/u', '/(\d(?:,-|:-)?[\s\x{a0}\x{202f}]?)(?:' . $names . ')(?![\p{L}\p{N}])/u' ),
            array( '¤', '$1¤' ),
            $text
        ) ?? $text;
    }

    /** @return list<string> */
    private static function lettersIn(DOMNode $context): array
    {
        $document = $context instanceof DOMDocument ? $context : $context->ownerDocument;
        if ( ! $document instanceof DOMDocument ) {
            return array();
        }
        self::$documents ??= new WeakMap();

        return self::$documents[$document] ??= self::repeatedLetters($document);
    }

    /** @return list<string> */
    private static function repeatedLetters(DOMDocument $document): array
    {
        $seen = array();
        $found = array();
        foreach ( $document->getElementsByTagName('*') as $element ) {
            if ( 0 < $element->childElementCount ) {
                continue;
            }
            $letters = self::lettersOf(trim($element->textContent ?? ''));
            if ( null === $letters || isset($found[$letters]) ) {
                continue;
            }
            $path = '';
            for ( $card = $element, $depth = 0; $card->parentNode instanceof DOMElement && $depth < self::CARD_DEPTH; $card = $card->parentNode, ++$depth ) {
                if ( 0 < $card->getElementsByTagName('img')->length ) {
                    $slot = spl_object_id($card->parentNode) . ' ' . $card->tagName . '.' . $card->getAttribute('class') . $path . ' ' . $letters;
                    if ( isset($seen[$slot]) && ! $card->isSameNode($seen[$slot]) ) {
                        $found[$letters] = true;
                        break;
                    }
                    $seen[$slot] = $card;
                }
                $path = '>' . $card->tagName . '.' . $card->getAttribute('class') . $path;
            }
        }

        return array() === $found ? self::purchaseLetters($document) : array_map('strval', array_keys($found));
    }

    /** @return list<string> The one kind of currency letters beside the page's only h1 and a button. */
    private static function purchaseLetters(DOMDocument $document): array
    {
        $headings = $document->getElementsByTagName('h1');
        $box = 1 === $headings->length ? $headings->item(0)->parentNode : null;
        while ( $box instanceof DOMElement && 'body' !== $box->tagName && 0 === $box->getElementsByTagName('button')->length ) {
            $box = $box->parentNode;
        }
        if ( ! $box instanceof DOMElement || in_array($box->tagName, array( 'body', 'html' ), true) ) {
            return array();
        }
        $found = array();
        foreach ( $box->getElementsByTagName('*') as $element ) {
            $letters = 0 < $element->childElementCount ? null : self::lettersOf(trim($element->textContent ?? ''));
            if ( null !== $letters ) {
                $found[$letters] = true;
            }
        }

        return 1 === count($found) ? array( (string) array_key_first($found) ) : array();
    }

    /** The currency letters of a text that is only a price, or null. */
    private static function lettersOf(string $text): ?string
    {
        if ( strlen($text) > 32 || 1 !== preg_match('/\d/', $text) ) {
            return null;
        }
        self::$pattern ??= implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), array_merge(array_keys(self::SYMBOLS), explode(' ', self::CODES))));
        if ( 1 !== preg_match('/^(?:(' . self::$pattern . ')[\s\x{a0}\x{202f}]?' . self::AMOUNT . '|' . self::AMOUNT . '[\s\x{a0}\x{202f}]?(' . self::$pattern . '))$/uD', $text, $parts) ) {
            return null;
        }

        return $parts[2] ?? $parts[1];
    }
}
