<?php

use PHPUnit\Framework\TestCase;

class HarborTokensTest extends TestCase
{
    private const KIT_TOKENS = [
        '--background', '--border', '--card', '--destructive', '--destructive-text', '--foreground',
        '--primary', '--primary-foreground', '--ring', '--shadow-md', '--shadow-sm', '--success',
    ];

    // The zine's brand palette is artwork and keeps its original pigments.
    private const ART_PALETTE = [
        '--hdp-mustard' => '#E8B517',
        '--hdp-ketchup' => '#C8322B',
        '--hdp-relish' => '#4E7D32',
        '--hdp-kraft' => '#D9C4A0',
    ];

    private function css(): string
    {
        return preg_replace('~/\*.*?\*/~s', '', file_get_contents(__DIR__.'/../Assets/css/hotdogpress.css'));
    }

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $harbor = PLUGINS_DIR.'/Harbor/Assets/css/tokens.css';
        if (is_readable($harbor)) {
            $tokens = file_get_contents($harbor);
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('/^\s*'.preg_quote($token, '/').'\s*:/m', $tokens);
            }
        }

        $css = $this->css();
        foreach (self::ART_PALETTE as $property => $colour) {
            $css = preg_replace('/([;{]\s*)'.preg_quote($property, '/').'\s*:\s*'.preg_quote($colour, '/').'\s*(?=;|})/', '$1', $css);
        }
        $css = preg_replace(
            '~\.hdp-dialog::backdrop\s*\{\s*background:\s*rgb\(0 0 0 / 50%\);\s*\}~',
            '',
            $css,
            1,
            $scrimCount,
        );
        $this->assertSame(1, $scrimCount, 'The scrim is dark in every theme');

        // Match the whole chain so an unknown outer property cannot hide behind a nested kit token.
        $outsideFallbacks = preg_replace_callback(
            '~\bvar\(\s*(--[\w-]+)\s*,(?<value>(?:[^()]++|\((?&value)\))*)\)~i',
            static fn (array $match): string => in_array($match[1], self::KIT_TOKENS, true) ? 'var()' : $match[0],
            $css,
        );
        $this->assertDoesNotMatchRegularExpression('~#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(~i', $outsideFallbacks, 'hotdogpress.css');
        $this->assertDoesNotMatchRegularExpression('~\bvar\(\s*--[\w-]+\s*\)~i', $css, 'Each var() needs a fallback');
    }

    public function testTemplatesHaveNoStaticStyle(): void
    {
        $templates = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../Template'));
        foreach ($templates as $file) {
            if ($file->getExtension() === 'php') {
                $this->assertDoesNotMatchRegularExpression(
                    '~\sstyle\s*=\s*["\'](?!--[\w-]+:\s*<\?=)~i',
                    file_get_contents($file->getPathname()),
                    $file->getPathname(),
                );
            }
        }
        $this->assertMatchesRegularExpression(
            '~\.hotdogpress-icon\s*\{[^}]*vertical-align:\s*-0\.2em;[^}]*margin-right:\s*0\.3em;[^}]*\}~s',
            $this->css(),
            'The bun icon keeps its alignment and spacing in the stylesheet',
        );
    }

    public function testPrivatePaletteAliasesKitTokens(): void
    {
        preg_match_all('/[;{]\s*(--hdp-[\w-]+)\s*:\s*([^;}]+)(?=;|})/', $this->css(), $declarations, PREG_SET_ORDER);
        $palette = [];
        foreach ($declarations as [, $property, $value]) {
            $value = trim($value);
            $this->assertArrayNotHasKey($property, $palette);
            $palette[$property] = $value;
            if (!isset(self::ART_PALETTE[$property])) {
                $this->assertMatchesRegularExpression('/^var\(('.implode('|', self::KIT_TOKENS).'),/', $value, $property);
            }
        }
        foreach (self::ART_PALETTE as $property => $colour) {
            $this->assertSame($colour, $palette[$property] ?? null, $property.' is part of the zine artwork');
        }
        $this->assertSame('var(--background, #FAF7F0)', $palette['--hdp-copy'] ?? null);
        $this->assertSame('var(--foreground, #1B1A17)', $palette['--hdp-toner'] ?? null);
    }
}
