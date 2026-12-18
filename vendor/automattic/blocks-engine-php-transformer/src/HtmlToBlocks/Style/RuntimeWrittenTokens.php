<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

/**
 * The classes and attributes a page's scripts may write after load, read
 * from script text. A write whose name is not a string literal (a variable, a
 * template, a whole `className`) may name anything, so it makes every class
 * (or attribute) runtime-written. Reading is deliberately over-inclusive: a
 * selector that names a written token keeps its authored text.
 */
final class RuntimeWrittenTokens
{
    /** Properties that reflect to the attribute of the same (lowercased) name. */
    private const REFLECTED = 'hidden|open|disabled|checked|selected|value|required|readOnly|multiple|src|href|title|id|lang|dir|type|name|placeholder|tabIndex';

    /** @var array<string, true> */
    private array $classes = array();
    /** @var array<string, true> */
    private array $attributes = array();
    private bool $anyClass = false;
    private bool $anyAttribute = false;

    /** @param list<string> $scripts */
    public static function fromScripts(array $scripts): self
    {
        $tokens = new self();
        foreach ($scripts as $script) $tokens->read($script);
        return $tokens;
    }

    /** @param array{classes: list<string>, attributes: list<string>} $tokens */
    public function writesAnyOf(array $tokens): bool
    {
        if (array() !== $tokens['classes'] && $this->anyClass) return true;
        if (array() !== $tokens['attributes'] && $this->anyAttribute) return true;
        foreach ($tokens['classes'] as $class) {
            if (isset($this->classes[$class]) || isset($this->attributes['class'])) return true;
        }
        foreach ($tokens['attributes'] as $attribute) {
            if (isset($this->attributes[$attribute])) return true;
        }
        return false;
    }

    private function read(string $script): void
    {
        if (preg_match_all('/\b(?:classList\s*\.\s*(add|remove|toggle|replace)|(addClass|removeClass|toggleClass))\s*\(([^()]*(?:\([^()]*\)[^()]*)*)\)/', $script, $calls, PREG_SET_ORDER)) {
            foreach ($calls as $call) {
                $arguments = array_map('trim', explode(',', $call[3]));
                // `toggle(name, force)`: the force argument names no class.
                if ('toggle' === $call[1] || 'toggleClass' === $call[2]) $arguments = array_slice($arguments, 0, 1);
                $this->readClassArguments($arguments);
            }
        }
        if (preg_match('/\bclassName\s*(?:=(?!=)|\+=)|\b(?:setAttribute|attr)\s*\(\s*["\']class["\']\s*,|\bremoveAttribute\s*\(\s*["\']class["\']/', $script)) $this->anyClass = true;
        if (preg_match_all('/\b(?:setAttribute|removeAttribute|toggleAttribute|removeAttr)\s*\(\s*([^,)]*)/', $script, $calls)) {
            foreach ($calls[1] as $name) $this->readAttributeName($name);
        }
        if (preg_match_all('/\.attr\s*\(\s*([^,)]*)\s*,/', $script, $calls)) {
            foreach ($calls[1] as $name) $this->readAttributeName($name);
        }
        if (preg_match_all('/\bdataset\s*(?:\.\s*([A-Za-z_$][\w$]*)|\[\s*(["\'])([^"\']+)\2\s*\]|\[)/', $script, $writes, PREG_SET_ORDER)) {
            foreach ($writes as $write) {
                $name = '' !== ($write[1] ?? '') ? $write[1] : ($write[3] ?? '');
                if ('' === $name) {
                    $this->anyAttribute = true;
                    continue;
                }
                $this->attributes['data-' . strtolower((string) preg_replace('/[A-Z]/', '-$0', $name))] = true;
            }
        }
        if (preg_match_all('/\.\s*(' . self::REFLECTED . ')\s*=(?!=)/', $script, $writes)) {
            foreach ($writes[1] as $name) $this->attributes[strtolower($name)] = true;
        }
        if (preg_match('/\.\s*style\s*(?:\.|\[|=(?!=))|\bcssText\b/', $script)) $this->attributes['style'] = true;
    }

    /** @param list<string> $arguments */
    private function readClassArguments(array $arguments): void
    {
        foreach ($arguments as $argument) {
            if ('' === $argument) continue;
            if (1 !== preg_match('/^(["\'])([^"\'\\\\]*)\1$/', $argument, $literal)) {
                $this->anyClass = true;
                continue;
            }
            foreach (preg_split('/\s+/', trim($literal[2]), -1, PREG_SPLIT_NO_EMPTY) ?: array() as $class) $this->classes[$class] = true;
        }
    }

    private function readAttributeName(string $name): void
    {
        $name = trim($name);
        if (1 === preg_match('/^(["\'])([A-Za-z_:][\w.:-]*)\1$/', $name, $literal)) {
            $this->attributes[strtolower($literal[2])] = true;
            return;
        }
        $this->anyAttribute = true;
    }
}
