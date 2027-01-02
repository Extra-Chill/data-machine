<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;

/**
 * A captured device document (and each copy of it a shared part repeats)
 * reaches the plan as a layout shell: shell discovery pairs device variants
 * and moves shared chrome by that wrapper. Once the documents are final, a
 * wrapper carrying nothing but its classes and the device-document gate is
 * written as a core/group instead. Custom properties nothing reads are left
 * out, as on any group. The gate attributes travel in
 * `metadata.blocksEngineRuntimeAttributes`, which the front end renders back
 * on the group (RuntimeAttributesRuntime) and the editor restates on the
 * block element (EditorRestingStateRuntime), so every rule and script keyed
 * on the gate keeps matching the same element.
 */
final class DeviceDocumentGroups
{
    /** The group metadata key the theme's render filter restates as element attributes. */
    private const RUNTIME_ATTRIBUTES = 'blocksEngineRuntimeAttributes';

    /** The document gate: runtime attributes the group renders on the front end and in the editor. */
    public const GATE_ATTRIBUTES = array(
        EngineMarker::DEVICE_SCOPE_ATTRIBUTE,
        CaptureEvidence::DEVICE_DOCUMENT,
        CaptureEvidence::DOCUMENT_SCOPE,
    );

    /**
     * @param array<int,array<string,mixed>> $documents
     * @param array<int,array<string,mixed>> $assets Stylesheets and scripts the documents are delivered with.
     * @return array<int,array<string,mixed>>
     */
    public static function documents(array $documents, array $assets): array
    {
        foreach ($documents as &$document) {
            if (!is_array($document) || !is_string($document['canonical_block_markup'] ?? null)) continue;
            $markup = self::markup($document['canonical_block_markup'], $assets);
            if ($markup === $document['canonical_block_markup']) continue;
            $document['canonical_block_markup'] = $markup;
            if (isset($document['content_hash'])) $document['content_hash'] = WordPressSitePlan::contentHash($markup);
        }
        unset($document);
        return $documents;
    }

    /** @param array<int,array<string,mixed>> $assets */
    private static function markup(string $markup, array $assets): string
    {
        if (!str_contains($markup, '/layout-shell ') || array() === array_filter(self::GATE_ATTRIBUTES, static fn(string $gate): bool => str_contains($markup, $gate))) return $markup;
        $edits = array();
        $stack = array();
        foreach ((new BlockMarkupIndex($markup))->tokens() as $token) {
            if ($token['self_closing']) continue;
            if (!$token['closing']) {
                $stack[] = $token + array('group' => self::opening($markup, $token, $assets));
                continue;
            }
            $open = array_pop($stack);
            if (!is_array($open) || null === $open['group']) continue;
            $closing = '</div>' . $token['token'];
            $start = $token['offset'] - strlen('</div>');
            if ($start < 0 || substr($markup, $start, strlen($closing)) !== $closing) continue;
            $edits[] = array($open['offset'], $open['group']['length'], $open['group']['markup']);
            $edits[] = array($start, strlen($closing), '</div><!-- /wp:group -->');
        }
        usort($edits, static fn(array $a, array $b): int => $b[0] <=> $a[0]);
        foreach ($edits as [$offset, $length, $replacement]) $markup = substr_replace($markup, $replacement, $offset, $length);
        return $markup;
    }

    /**
     * The core/group opening standing for a device-document layout shell, or
     * null when the shell carries anything a group could not.
     *
     * @param array{token:string,offset:int,name:string,attributes:string} $token
     * @param array<int,array<string,mixed>> $assets
     * @return array{markup:string,length:int}|null
     */
    private static function opening(string $markup, array $token, array $assets): ?array
    {
        if (!str_ends_with($token['name'], '/layout-shell')) return null;
        $attrs = json_decode($token['attributes'], true);
        if (!is_array($attrs) || array() !== array_diff(array_keys($attrs), array('wrappers', 'className', 'metadata'))) return null;
        $wrappers = $attrs['wrappers'] ?? null;
        if (!is_array($wrappers) || 1 !== count($wrappers) || 'div' !== ($wrappers[0]['tagName'] ?? null)) return null;
        $attributes = $wrappers[0]['attributes'] ?? null;
        if (!is_array($attributes) || array() === array_intersect_key($attributes, array_flip(self::GATE_ATTRIBUTES))) return null;
        if (is_string($attributes['style'] ?? null) && self::onlyUnreadVariables($attributes['style'], $markup, $assets)) unset($attributes['style']);
        // Captured runtime state classes stay identity evidence, as on any group.
        $runtime = array_intersect_key($attributes, array_flip(array_merge(self::GATE_ATTRIBUTES, array(CaptureEvidence::RUNTIME_STATE_CLASSES))));
        if (array() !== array_diff_key($attributes, $runtime, array('class' => true))) return null;
        foreach ($runtime as $value) if (!is_string($value)) return null;
        $metadata = is_array($attrs['metadata'] ?? null) ? $attrs['metadata'] : array();
        if (isset($metadata[self::RUNTIME_ATTRIBUTES]) && !is_array($metadata[self::RUNTIME_ATTRIBUTES])) return null;
        $metadata[self::RUNTIME_ATTRIBUTES] = $runtime + ($metadata[self::RUNTIME_ATTRIBUTES] ?? array());
        ksort($metadata[self::RUNTIME_ATTRIBUTES]);
        // The shell's wrapper opening follows its comment verbatim.
        $wrapperStart = $token['offset'] + strlen($token['token']);
        if (1 !== preg_match('/\G<div\b[^>]*>/', $markup, $wrapper, 0, $wrapperStart)) return null;
        $classes = array_values(array_filter(preg_split('/\s+/', trim((string) ($attributes['class'] ?? ''))) ?: array(), static fn(string $class): bool => '' !== $class && 'wp-block-group' !== $class));
        $group = array_merge(array() === $classes ? array() : array('className' => implode(' ', $classes)), array('metadata' => $metadata));
        return array(
            'markup' => '<!-- wp:group ' . BlockAttributes::encode($group) . ' --><div class="' . htmlspecialchars(trim('wp-block-group ' . implode(' ', $classes)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">',
            'length' => strlen($token['token']) + strlen($wrapper[0]),
        );
    }

    /** @param array<int,array<string,mixed>> $assets */
    private static function onlyUnreadVariables(string $style, string $markup, array $assets): bool
    {
        $markup = str_replace('\\u002d', '-', $markup);
        foreach (CssValueSplitter::splitTopLevel($style, array(';')) as $declaration) {
            $name = trim(explode(':', $declaration, 2)[0]);
            if ('' === $name) continue;
            if (!str_starts_with($name, '--') || 1 === preg_match('/var\(\s*' . preg_quote($name, '/') . '(?![\w-])/', $markup)) return false;
            foreach ($assets as $asset) if (is_string($asset['content'] ?? null) && str_contains($asset['content'], $name)) return false;
        }
        return true;
    }
}
