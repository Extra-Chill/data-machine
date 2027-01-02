<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use InvalidArgumentException;

/**
 * The theme files every site plan writes around its documents.
 *
 * `style.css` and `theme.json` scaffold the theme, `functions.php` bootstraps
 * its assets, scripts and runtime, and `document-canvas.php` is written when a
 * document root needs it. Each template and template part is written beside
 * them. Validation rebuilds the bootstrap and canvas from the plan and proves
 * the plan's writes hold exactly those bytes.
 */
final class ThemeScaffold
{
    /** @param array<int,array<string,mixed>> $assets @param array<int,array<string,string>> $templates @param array<int,array<string,mixed>> $parts @param array<int,array<string,mixed>> $pages @param array<int,array<string,mixed>> $menus @return array<int,array<string,mixed>> */
    public static function writes(array $assets, array $templates, array $parts, array $scripts, array $theme, array $tokens, array $pages = array(), array $menus = array(), bool $runtimeEmoji = false, array $rootDocuments = array(), ?string $bootstrapSource = null, array $fallbacks = array()): array
    {
        $writes = array(PlanWrites::inline('theme_scaffold', 'style.css', "/*\nTheme Name: Blocks Engine Site\nText Domain: blocks-engine-site\n*/\n"), PlanWrites::inline('theme_scaffold', 'theme.json', json_encode($theme, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"));
        $writes[] = PlanWrites::inline('theme_bootstrap', 'functions.php', $bootstrapSource ?? ThemeBootstrap::functionsPhp($assets, $scripts, $parts, $tokens, $templates, $pages, $menus, $runtimeEmoji, $rootDocuments, $fallbacks));
        if (DocumentRootContext::needsCanvas(array_merge($pages, $rootDocuments))) $writes[] = PlanWrites::inline('theme_scaffold', 'document-canvas.php', DocumentRootContext::canvas());
        foreach ( $templates as $template ) $writes[] = PlanWrites::inline('theme_template', $template['target_path'], $template['canonical_block_markup']);
        foreach ( $parts as $part ) $writes[] = PlanWrites::inline('theme_template_part', 'parts/' . $part['slug'] . '.html', $part['canonical_block_markup']);
        return $writes;
    }

    /** @param array<string,mixed> $plan @param array<string,array<string,mixed>> $writes */
    public static function assertValid(array $plan, array $writes): void
    {
        $style = $writes['style.css'] ?? null;
        $themeJson = $writes['theme.json'] ?? null;
        if (!is_array($style) || 'theme_scaffold' !== ($style['kind'] ?? null) || 'wordpress-site-plan/style.css' !== ($style['source_path'] ?? null) || !preg_match('/^\/\*\nTheme Name:\s+[^\n]+\nText Domain:\s+[a-z0-9-]+\n\*\/\n$/', (string) ($style['payload']['data'] ?? ''))) throw new InvalidArgumentException('WordPress site plan style.css scaffold is invalid.');
        if (!is_array($themeJson) || 'theme_scaffold' !== ($themeJson['kind'] ?? null) || 'wordpress-site-plan/theme.json' !== ($themeJson['source_path'] ?? null)) throw new InvalidArgumentException('WordPress site plan theme.json scaffold is invalid.');
        try { $theme = json_decode((string) $themeJson['payload']['data'], true, 512, JSON_THROW_ON_ERROR); } catch (\JsonException) { throw new InvalidArgumentException('WordPress site plan theme.json is not valid JSON.'); }
        if (!is_array($theme) || 3 !== ($theme['version'] ?? null) || !is_array($theme['settings'] ?? null) || !is_array($theme['styles'] ?? null)) throw new InvalidArgumentException('WordPress site plan theme.json shape is unsupported.');
        $bootstrap = $writes['functions.php'] ?? null;
        $scriptLoading = DocumentScripts::loading($plan['pages'], $plan['template_parts'], $plan['assets'], $plan['reference_tokens'], $plan['operations'], $plan['runtime_declarations'], $plan['theme']['document_roots'] ?? array());
        // A published plan's bootstrap was derived from the engine-named plan
        // before ClassPublisher renamed it; published content cannot re-derive it.
        $published = isset($plan[ClassPublisher::MAP_KEY]);
        $collectionCss = $published ? '' : ListingQueryPresentation::collectionCss(RuntimeDeclarations::materialize($plan['runtime_declarations'], $plan['runtime_records'] ?? array()), $plan['runtime_entity_records'] ?? array());
        if (!is_array($bootstrap) || 'theme_bootstrap' !== ($bootstrap['kind'] ?? null) || 'wordpress-site-plan/functions.php' !== ($bootstrap['source_path'] ?? null)) throw new InvalidArgumentException('WordPress site plan functions.php bootstrap is invalid.');
        if (!$published) {
            $actual = $bootstrap['canonical_payload'] ?? $bootstrap['payload']['data'] ?? null;
            $expected = ThemeBootstrap::functionsPhp($plan['assets'], $scriptLoading['scripts'], $plan['template_parts'], $plan['reference_tokens'], $plan['templates'], $plan['pages'], $plan['menus'], 'wordpress' === ($plan['theme']['runtime_emoji'] ?? null), $plan['theme']['document_roots'] ?? array(), $plan['quality']['fallbacks'] ?? array(), $collectionCss, $plan['theme']['post_date_months'] ?? array());
            $expected .= ScriptHooks::bootstrapSuffix($plan);
            // The submitted bytes were already checked strictly. If generated
            // markup needed recovery, reproduce the source-less edit on the
            // expected bytes only; never repair a submitted plan here.
            if ($expected !== $actual && LocalBrowserReferences::recoverWrite('functions.php', $expected, $bootstrap['source_path'], static fn(): ?string => null) !== $actual) throw new InvalidArgumentException('WordPress site plan functions.php bootstrap is invalid.');
        }
        if (DocumentRootContext::needsCanvas(array_merge($plan['pages'], $plan['theme']['document_roots'] ?? array()))) {
            $canvas = $writes['document-canvas.php'] ?? null;
            if (!is_array($canvas) || 'theme_scaffold' !== ($canvas['kind'] ?? null) || 'wordpress-site-plan/document-canvas.php' !== ($canvas['source_path'] ?? null) || DocumentRootContext::canvas() !== ($canvas['payload']['data'] ?? null)) throw new InvalidArgumentException('WordPress site plan document canvas is invalid.');
        }
    }
}
