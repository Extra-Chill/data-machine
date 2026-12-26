<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\PackedCascadeFootprint;
use Automattic\BlocksEngine\PhpTransformer\Css\RouteSelectorMatchIndex;
use Automattic\BlocksEngine\PhpTransformer\Css\RouteSelectorMatchSharing;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

/** Batches cascade proofs on first demand, retaining no route DOM between batches. */
final class SupportCascadeFootprints
{
    private readonly CssStylesheetTransformer $transformer;
    private readonly PackedCascadeFootprint $codec;
    private readonly RouteSelectorMatchSharing $sharing;
    private array $owners = array();
    private array $sources = array();
    private array $local = array();
    private array $global = array();
    private array $rules = array();
    private array $sheetIds = array();
    private array $sheetIdsByContent = array();
    private array $structures = array();
    private array $batches = array();
    private array $requested = array();
    private int $parses = 0;
    private int $computed = 0;
    private int $bytes = 0;
    public int $relativeChecks = 0;

    public function __construct(private readonly array $documents, array $canonicalSources, private readonly string $sharedMarkup, private readonly bool $measure = false)
    {
        $this->transformer = new CssStylesheetTransformer();
        $this->codec = new PackedCascadeFootprint();
        $this->sharing = new RouteSelectorMatchSharing();
        foreach ($canonicalSources as $source) $this->registerOwner($source, true);
    }

    private function registerOwner(string $owner, bool $canonical): void
    {
        if (isset($this->owners[$owner])) return;
        $markup = $this->documents[$owner]['canonical_block_markup'] ?? null;
        $attributes = $this->attributes($owner);
        // Equal parser inputs can be grouped without ever building a DOM.
        $key = !$canonical || !is_string($markup) || '' === trim($markup) ? 'missing' : hash('sha256', $markup) . hash('sha256', serialize($attributes));
        $this->sources[$key][] = $owner;
        $this->owners[$owner] = $key;
    }

    private function attributes(string $owner): array
    {
        $metadata = $this->documents[$owner]['document_metadata'] ?? array();
        return array('html' => $metadata['root_attributes'] ?? array(), 'body' => $metadata['body_attributes'] ?? array());
    }

    public function add(array $member): void
    {
        $css = $member['asset']['content'];
        $this->sheetIds[$member['id']] = $this->sheetIdsByContent[$css] ??= $member['id'];
        if (null === $member['owners']) {
            $this->global[$member['id']] = $member;
        } else {
            foreach ($member['owners'] as $owner) {
                $this->registerOwner($owner, false);
                $this->local[$owner][$member['id']] = $member;
            }
        }
    }

    public function get(int $id, string $owner): ?string
    {
        if ($this->measure) $this->requested[$owner][$id] = true;
        $key = $this->owners[$owner];
        if (!isset($this->batches[$key])) $this->buildBatch($key);
        // An omitted pair has no compatible peer on this owner. Returning
        // unknown also keeps the fold conservative if a new caller asks for it.
        return $this->structures[$this->batches[$key]][$this->sheetIds[$id]] ?? null;
    }

    private function buildBatch(string $key): void
    {
        $members = array();
        foreach ($this->sources[$key] as $owner) {
            $visible = $this->global + ($this->local[$owner] ?? array());
            // A fixed item can only be crossed by a later moving member.
            // Moving members can meet in either order after earlier folding
            // has placed a contribution in a slot ahead of its original row.
            $moving = $firstMovingSlot = $lastMoving = $firstFixed = array();
            foreach ($visible as $id => $member) {
                foreach ($member['buckets'] as $bucket) {
                    $layer = $member['layer'];
                    if ($member['fixed']) {
                        $firstFixed[$bucket][$layer] = min($id, $firstFixed[$bucket][$layer] ?? $id);
                    } else {
                        $moving[$bucket][$layer] = ($moving[$bucket][$layer] ?? 0) + 1;
                        if ($member['first_slot'] < $id) {
                            $firstMovingSlot[$bucket][$layer] = min($member['first_slot'], $firstMovingSlot[$bucket][$layer] ?? $id);
                            $lastMoving[$bucket][$layer] = max($id, $lastMoving[$bucket][$layer] ?? $id);
                        }
                    }
                }
            }
            foreach ($visible as $id => $member) {
                foreach ($member['buckets'] as $bucket) {
                    $layer = $member['layer'];
                    $possible = $member['fixed']
                        ? ($firstMovingSlot[$bucket][$layer] ?? $id) < $id && $id < $lastMoving[$bucket][$layer]
                        : $moving[$bucket][$layer] > 1 || max($firstFixed[$bucket][$layer] ?? $id, $member['first_slot']) < $id;
                    if ($possible) {
                        $members[$id] = $member;
                        break;
                    }
                }
            }
        }
        $owner = $this->sources[$key][0];
        $documents = array();
        if ('missing' !== $key) {
            $dom = HtmlSerialization::parseDocument('<html><body>' . $this->documents[$owner]['canonical_block_markup'] . "\n" . $this->sharedMarkup . '</body></html>');
            foreach ($this->attributes($owner) as $tag => $attributes) {
                $element = $dom->getElementsByTagName($tag)->item(0);
                foreach ($attributes as $name => $value) $element?->setAttribute((string) $name, (string) $value);
            }
            $documents[$owner] = $dom;
            ++$this->parses;
        }
        $index = new RouteSelectorMatchIndex($documents, indexRelativeSelectors: true, sharing: $this->sharing);
        $structure = $this->batches[$key] = $index->structureKey($owner) ?? $key;
        foreach ($members as $id => $member) {
            $id = $this->sheetIds[$id];
            if (array_key_exists($id, $this->structures[$structure] ?? array())) continue;
            if (!array_key_exists($id, $this->rules)) {
                $rules = $this->transformer->cascadeFootprintRules($member['asset']['content']);
                $this->rules[$id] = null === $rules ? null : array_map(fn (array $rule): array => array('arms' => $rule['arms'], 'masks' => $this->codec->masks($rule['families'])), $rules);
            }
            $rules = $this->rules[$id];
            $packed = null === $rules ? null : $this->codec->build($rules, $index, $owner);
            $this->structures[$structure][$id] = $packed;
            ++$this->computed;
            $this->bytes += strlen($packed ?? '');
        }
        $this->relativeChecks += $index->relativeMatchChecks();
    }

    /** @return array{parses:int,structures:int,computed:int,requested:int,packed_bytes:int} */
    public function workCounts(): array
    {
        return array('parses' => $this->parses, 'structures' => count(array_diff(array_unique($this->batches), array('missing'))), 'computed' => $this->computed, 'requested' => array_sum(array_map('count', $this->requested)), 'packed_bytes' => $this->bytes);
    }
}
