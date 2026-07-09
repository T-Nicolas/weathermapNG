<?php

use PHPUnit\Framework\TestCase;
use LibreNMS\Plugins\WeathermapNG\Services\LegacyMapConverter;

class LegacyMapConverterTest extends TestCase
{
    private function convertFixture(): array
    {
        $conf = file_get_contents(__DIR__ . '/fixtures/legacy-example.conf');
        return (new LegacyMapConverter())->convert($conf);
    }

    public function test_global_directives_become_options_and_title(): void
    {
        $result = $this->convertFixture();

        $this->assertSame(1000, $result['options']['width']);
        $this->assertSame(700, $result['options']['height']);
        $this->assertSame('#f0f0f0', $result['options']['background']);
        $this->assertSame('Core Network Overview', $result['title']);
    }

    public function test_nodes_are_parsed_with_labels_and_positions(): void
    {
        $result = $this->convertFixture();
        $nodes = $this->keyById($result['nodes']);

        $this->assertCount(3, $result['nodes']);
        $this->assertSame('Core Router 1', $nodes['core1']['label']);
        $this->assertSame(200, $nodes['core1']['x']);
        $this->assertSame(150, $nodes['core1']['y']);
    }

    public function test_relative_position_is_resolved_against_base_node(): void
    {
        $result = $this->convertFixture();
        $nodes = $this->keyById($result['nodes']);

        // edge1 is POSITION core1 0 250 -> core1(200,150) + (0,250)
        $this->assertSame(200, $nodes['edge1']['x']);
        $this->assertSame(400, $nodes['edge1']['y']);
    }

    public function test_node_target_records_hostname_hint(): void
    {
        $result = $this->convertFixture();
        $nodes = $this->keyById($result['nodes']);

        $this->assertSame('core1.example.net', $nodes['core1']['meta']['hostname']);
    }

    public function test_links_carry_endpoints_bandwidth_and_port(): void
    {
        $result = $this->convertFixture();
        $link = $this->linkByEndpoints($result['links'], 'core1', 'core2');

        $this->assertNotNull($link);
        $this->assertSame(10_000_000_000, $link['bandwidth_bps']);
        $this->assertSame(442, $link['port_id_a']);
        $this->assertNull($link['port_id_b']);
        $this->assertSame('core1.example.net', $link['style']['legacy']['hostname']);
    }

    public function test_bandwidth_with_two_values_uses_the_larger(): void
    {
        $result = $this->convertFixture();
        $link = $this->linkByEndpoints($result['links'], 'core1', 'edge1');

        // BANDWIDTH 1G 500M -> max(1e9, 5e8)
        $this->assertSame(1_000_000_000, $link['bandwidth_bps']);
    }

    public function test_link_default_and_via_are_applied(): void
    {
        $result = $this->convertFixture();
        $link = $this->linkByEndpoints($result['links'], 'core1', 'core2');

        $this->assertSame('curved', $link['style']['via_style']);       // from LINK DEFAULT
        $this->assertSame(3.0, $link['style']['width']);                // from LINK DEFAULT
        $this->assertSame([['x' => 500, 'y' => 100]], $link['style']['via_points']);
    }

    public function test_per_link_width_overrides_default(): void
    {
        $result = $this->convertFixture();
        $link = $this->linkByEndpoints($result['links'], 'core1', 'edge1');

        $this->assertSame(2.0, $link['style']['width']);
    }

    public function test_kilo_1024_switches_to_binary_multipliers(): void
    {
        $conf = "KILO 1024\nLINK l\nNODES a b\nBANDWIDTH 1G\n";
        $result = (new LegacyMapConverter())->convert($conf);

        $this->assertSame(1024 ** 3, $result['links'][0]['bandwidth_bps']);
    }

    public function test_self_link_is_skipped_with_warning(): void
    {
        $conf = "LINK loop\nNODES a a\n";
        $result = (new LegacyMapConverter())->convert($conf);

        $this->assertCount(0, $result['links']);
        $this->assertNotEmpty($result['warnings']);
    }

    /** @param array<int,array<string,mixed>> $nodes */
    private function keyById(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $out[$node['id']] = $node;
        }
        return $out;
    }

    /** @param array<int,array<string,mixed>> $links */
    private function linkByEndpoints(array $links, string $src, string $dst): ?array
    {
        foreach ($links as $link) {
            if ($link['source'] === $src && $link['target'] === $dst) {
                return $link;
            }
        }
        return null;
    }
}
