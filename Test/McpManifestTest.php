<?php
require_once 'tests/units/Base.php';

use Kanboard\Plugin\HotDogPress\Model\DogValidator;
use Kanboard\Plugin\HotDogPress\Model\PageLayouts;
use Kanboard\Plugin\HotDogPress\Plugin;
use KanboardTests\units\Base;

// mcp-tools.json against the plugin and the suite's description rules.
class McpManifestTest extends Base
{
    private function manifest(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../mcp-tools.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    // Kills: a forgotten version bump, a tool naming a handler that is gone, a handler no tool names, a lost dependency.
    public function testTheManifestMatchesThePlugin(): void
    {
        $manifest = $this->manifest();
        $plugin = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true);
        $this->assertSame([$plugin['name'], $plugin['version']], [$manifest['plugin'], $manifest['version']]);
        $this->assertSame('0.7.0', array_column($plugin['recommends'], 'min_version', 'plugin')['McpServer']);
        $handlers = (new Plugin($this->container))->getMcpHandlers();
        $this->assertContainsOnlyInstancesOf(\Closure::class, $handlers);
        $this->assertSame(array_keys($handlers), array_merge(...array_map(static fn (array $t): array => array_column($t['actions'], 'handler'), $manifest['tools'])));
    }

    // Kills: an argument declared but not described, or the other way round; a write open to read-only tokens.
    public function testToolsDeclareTheirArgumentsAndEffects(): void
    {
        [$zines, $edit] = $this->manifest()['tools'];
        $this->assertSame([true, true], [$zines['annotations']['readOnlyHint'], $zines['readTokens']]);
        $this->assertSame(['readOnlyHint' => false], $edit['annotations']);
        $this->assertArrayNotHasKey('readTokens', $edit);
        foreach ([$zines, $edit] as $tool) {
            $used = array_unique(array_merge(...array_map(static fn (array $a): array => [...$a['params']['required'], ...$a['params']['optional']], $tool['actions'])));
            $this->assertEqualsCanonicalizing(array_keys($tool['argumentSchemas']), $used);
        }
    }

    // Kills: a slot, layout, look or paper offered that the plugin lacks, or a slot described under the wrong layout.
    public function testTheSlotArgumentsAreTheLayouts(): void
    {
        $edit = $this->manifest()['tools'][1];
        $layouts = array_filter(PageLayouts::SLOTS);
        $arguments = $edit['argumentSchemas'];
        $this->assertSame(array_keys($layouts), $arguments['layout']['enum']);
        $this->assertSame(PageLayouts::LOOKS, $arguments['look']['enum']);
        $this->assertEqualsCanonicalizing(DogValidator::PAPERS, $arguments['paper']['enum']);
        $slots = array_unique(array_merge(...array_values(array_map(array_keys(...), $layouts))));
        $this->assertEqualsCanonicalizing($slots, $edit['actions'][2]['params']['optional']);
        foreach ($slots as $slot) {
            $this->assertMatchesRegularExpression('/^Slot of ([^.]+)\./', $arguments[$slot]['description'], $slot);
            preg_match('/^Slot of ([^.]+)\./', $arguments[$slot]['description'], $m);
            $named = explode(', ', preg_replace('/ \([^)]*\)/', '', $m[1]));
            $this->assertSame(array_keys(array_filter($layouts, static fn (array $l): bool => isset($l[$slot]))), $named, $slot);
        }
    }

    // Kills: text over the suite's budget, which some clients cut or drop.
    public function testTheDescriptionsFitTheBudget(): void
    {
        foreach ($this->manifest()['tools'] as $tool) {
            $name = $tool['name'];
            $this->assertMatchesRegularExpression('/^hotdogpress_[a-z]+$/', $name);
            $this->assertLessThanOrEqual(32, strlen($name));
            $this->assertMatchesRegularExpression('/^[^_]+ [^_]+$/', $tool['title']);
            $this->assertLessThanOrEqual(64, strlen($tool['title']));
            $text = $tool['description'];
            $this->assertGreaterThanOrEqual(200, strlen($text), $name);
            $this->assertLessThanOrEqual(600, strlen($text), $name);
            $sentences = preg_split('/\.\s+/', $text);
            $this->assertGreaterThanOrEqual(2, count($sentences), $name);
            $this->assertLessThanOrEqual(5, count($sentences), $name);
            $this->assertLessThan(250, strlen($sentences[0]), $name);
            $this->assertStringContainsString('Hot Dog Press', $sentences[0]);
            $this->assertLessThanOrEqual(8, count($tool['actions']));
            foreach ($tool['actions'] as $action) {
                foreach (explode('_', $action['name']) as $word) {
                    $this->assertStringContainsStringIgnoringCase($word, $text, $name.' says '.$action['name']);
                }
            }
            foreach ($tool['argumentSchemas'] as $argument => $schema) {
                $this->assertLessThanOrEqual(160, strlen($schema['description'] ?? ''), "$name.$argument");
            }
            $this->assertLessThan(5000, strlen(json_encode(self::published($tool), JSON_UNESCAPED_SLASHES)), $name);
        }
    }

    /** The input schema as McpServer publishes it (Tools/FoldSpec.php inputSchema). */
    private static function published(array $tool): array
    {
        $properties = ['action' => ['type' => 'string', 'enum' => array_column($tool['actions'], 'name'), 'description' => 'Action to run']];
        $usage = [];
        foreach ($tool['actions'] as $action) {
            foreach (['required', 'optional'] as $kind) {
                foreach ($action['params'][$kind] as $argument) {
                    $usage[$argument][] = "{$action['name']} ($kind)";
                }
            }
        }
        foreach ($usage as $argument => $actions) {
            $schema = $tool['argumentSchemas'][$argument];
            $properties[$argument] = ['description' => trim(($schema['description'] ?? '').' Used by '.implode(', ', $actions).'.')] + $schema;
        }
        return ['type' => 'object', 'properties' => $properties, 'required' => ['action']];
    }
}
