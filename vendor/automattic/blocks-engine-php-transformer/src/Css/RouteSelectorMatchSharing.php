<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

/** Selector equivalences that can outlive a streamed document, without retaining its DOM. */
final class RouteSelectorMatchSharing
{
    public readonly CssSelectorMatchCache $matches;

    /** @var array<string, array<string, int>> */
    private array $ids = array();
    private const MAX_KEYS = 131072;
    private const MAX_KEY_BYTES = 16777216;

    private int $count = 0;
    private int $bytes = 0;

    public function __construct()
    {
        $this->matches = new CssSelectorMatchCache();
    }

    /** Zero means this signature is not retained in the shared cache. */
    public function intern(string $kind, string $key): int
    {
        if (isset($this->ids[$kind][$key])) return $this->ids[$kind][$key];
        // Generated route-local attributes must not build a second site-wide index.
        if ($this->count >= self::MAX_KEYS || $this->bytes + strlen($key) > self::MAX_KEY_BYTES) return 0;
        $this->bytes += strlen($key);
        return $this->ids[$kind][$key] = ++$this->count;
    }
}
