<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Support\PublicationDate;


/**
 * An artifact file's declared content record (`metadata.declared_content`):
 * the source title, slug, publication and modification dates, author, taxonomy
 * terms (tags) and categories, and whether the file is a term archive (of
 * which taxonomy, and whether the exporter generated it rather than capturing it). Invalid fields are dropped;
 * a record with no valid field is dropped entirely.
 */
final class DeclaredContent
{
    public const PROVENANCE = 'metadata:content_index';

    /** @return array{title?:string,slug?:string,published?:string,updated?:string,author?:string,terms?:list<string>,categories?:list<string>,term_archive?:array{name:string,taxonomy?:'category',generated?:true}}|null */
    public static function sanitize(mixed $value): ?array
    {
        if (!is_array($value)) return null;
        $declared = array();
        // An explicit empty title declares an untitled source, not missing data.
        if (is_string($value['title'] ?? null)) $declared['title'] = $value['title'];
        $slug = is_string($value['slug'] ?? null) ? strtolower(trim($value['slug'])) : '';
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,199}$/', $slug)) $declared['slug'] = $slug;
        foreach (array('published', 'updated') as $key) {
            $date = is_string($value[$key] ?? null) ? trim($value[$key]) : '';
            if ('' !== $date && null !== PublicationDate::normalize($date)) $declared[$key] = $date;
        }
        $author = self::name($value['author'] ?? null);
        if (null !== $author) $declared['author'] = $author;
        foreach (array('terms', 'categories') as $key) {
            if (!is_array($value[$key] ?? null)) continue;
            $terms = array();
            foreach (array_slice(array_values($value[$key]), 0, 256) as $term) {
                $name = self::name($term);
                if (null !== $name) $terms[$name] = true;
            }
            if (array() !== $terms) $declared[$key] = array_map('strval', array_keys($terms));
        }
        $archiveName = is_array($value['term_archive'] ?? null) ? self::name($value['term_archive']['name'] ?? null) : null;
        // A generated archive is a stand-in listing the source never rendered.
        if (null !== $archiveName) $declared['term_archive'] = array('name' => $archiveName)
            + ('category' === ($value['term_archive']['taxonomy'] ?? null) ? array('taxonomy' => 'category') : array())
            + (true === ($value['term_archive']['generated'] ?? null) ? array('generated' => true) : array());
        return array() === $declared ? null : $declared;
    }

    private static function name(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        $name = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        return '' === $name || mb_strlen($name, 'UTF-8') > 200 ? null : $name;
    }
}
