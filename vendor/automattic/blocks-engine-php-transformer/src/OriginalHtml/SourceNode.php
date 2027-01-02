<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\OriginalHtml;

/** One element, text or comment of a source document, with its exact byte range in the source. */
final class SourceNode
{
    /** @var list<SourceNode> */
    public array $children = array();
    public ?SourceNode $parent = null;
    /** Byte offset after the start tag. */
    public int $openEnd = 0;
    /** Byte offset of the end tag, or null when the source leaves it out. */
    public ?int $closeStart = null;
    public int $end = 0;
    /**
     * The source nests tags in an order a tree cannot keep. The bytes are still
     * right, so the element is carried whole instead of being taken apart.
     */
    public bool $opaque = false;

    /**
     * @param string                $type       element, text or comment.
     * @param string                $tag        Lowercase element name.
     * @param string                $value      Decoded text, or comment data.
     * @param array<string,string>  $attributes Decoded attributes in source order.
     * @param int|null              $start      Null for an element the source implies but does not write.
     */
    public function __construct(
        public readonly string $type,
        public readonly string $tag = '',
        public readonly string $value = '',
        public array $attributes = array(),
        public readonly ?int $start = null,
    ) {
    }

    public function isElement(): bool
    {
        return 'element' === $this->type;
    }

    public function isComment(): bool
    {
        return 'comment' === $this->type;
    }

    public function isBlank(): bool
    {
        return $this->isComment() || ('text' === $this->type && '' === Whitespace::trim($this->value));
    }

    public function attribute(string $name): ?string
    {
        return $this->attributes[$name] ?? null;
    }

    public function classes(): string
    {
        return Whitespace::collapse($this->attributes['class'] ?? '');
    }

    /** A template's content belongs to its script, not to the page. @return list<SourceNode> */
    public function visibleChildren(): array
    {
        return 'template' === $this->tag ? array() : $this->children;
    }

    /** @return list<SourceNode> */
    public function realChildren(): array
    {
        return array_values(array_filter($this->visibleChildren(), static fn(self $child): bool => !$child->isBlank()));
    }

    public function text(): string
    {
        if ('text' === $this->type) return $this->value;
        $text = '';
        foreach ($this->visibleChildren() as $child) $text .= $child->text();

        return $text;
    }

    public function hasText(): bool
    {
        return '' !== Whitespace::trim($this->text());
    }

    /** @param callable(SourceNode):bool $matches */
    public function find(callable $matches): ?self
    {
        foreach ($this->visibleChildren() as $child) {
            if ($matches($child)) return $child;
            $found = $child->find($matches);
            if (null !== $found) return $found;
        }

        return null;
    }

    public function findTag(string $tag): ?self
    {
        return $this->find(static fn(self $node): bool => $tag === $node->tag);
    }

    /** @param callable(SourceNode):bool $matches @return list<SourceNode> */
    public function findAll(callable $matches): array
    {
        $found = array();
        foreach ($this->visibleChildren() as $child) {
            if ($matches($child)) $found[] = $child;
            array_push($found, ...$child->findAll($matches));
        }

        return $found;
    }
}
