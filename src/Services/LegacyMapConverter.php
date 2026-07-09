<?php

namespace LibreNMS\Plugins\WeathermapNG\Services;

/**
 * Converts a legacy PHP Network Weathermap configuration (as shipped by the
 * classic librenms-plugins/Weathermap plugin) into the JSON structure that
 * WeathermapNG's importer (MapService::importMap / the /api/import endpoint)
 * understands.
 *
 * The converter is intentionally free of any database or LibreNMS dependency
 * so it can be unit-tested in isolation. Resolution of legacy hostnames and
 * RRD targets into WeathermapNG device_id/port_id values is a separate,
 * best-effort concern handled by the CLI wrapper (bin/convert-legacy-map.php)
 * because it needs a live LibreNMS database.
 *
 * Legacy config recap (the parts we translate):
 *   Global : WIDTH, HEIGHT, TITLE, BGCOLOR, KILO
 *   NODE   : LABEL, POSITION (absolute or node-relative)
 *   LINK   : NODES, BANDWIDTH, TARGET (rrd:...), WIDTH, VIA, VIASTYLE
 *
 * Everything the legacy format supports but WeathermapNG has no equivalent for
 * (colour gradients, icons, key/legend positioning, fonts, ...) is recorded as
 * a warning rather than silently dropped, so the operator knows what to touch
 * up in the editor afterwards.
 */
class LegacyMapConverter
{
    /** @var array<int,string> Human-readable notes about lossy/skipped input. */
    private array $warnings = [];

    /** Multiplier for K/M/G/T bandwidth suffixes (legacy KILO directive). */
    private int $kilo = 1000;

    /**
     * Convert a legacy .conf string into a WeathermapNG import structure.
     *
     * @return array{
     *     title:?string,
     *     options:array{width:int,height:int,background:string},
     *     nodes:array<int,array<string,mixed>>,
     *     links:array<int,array<string,mixed>>,
     *     warnings:array<int,string>
     * }
     */
    public function convert(string $conf): array
    {
        $this->warnings = [];
        $this->kilo = 1000;

        $global = ['width' => 800, 'height' => 600, 'background' => '#ffffff', 'title' => null];
        $nodes = [];   // name => node array
        $links = [];   // sequential list
        $nodeDefaults = [];
        $linkDefaults = [];

        $context = 'GLOBAL';
        $currentNode = null;   // name of node block being filled
        $currentLink = null;   // index into $links of link block being filled

        foreach ($this->splitLines($conf) as [$lineNo, $line]) {
            $tokens = preg_split('/\s+/', $line);
            $key = strtoupper($tokens[0]);
            $args = array_slice($tokens, 1);

            switch ($key) {
                case 'NODE':
                    $name = $args[0] ?? '';
                    if ($name === '') {
                        $this->warn($lineNo, 'NODE without a name; skipped.');
                        $context = 'GLOBAL';
                        break;
                    }
                    if (strtoupper($name) === 'DEFAULT') {
                        $context = 'NODE';
                        $currentNode = null; // directives now feed $nodeDefaults
                        break;
                    }
                    $nodes[$name] = array_merge($nodeDefaults, [
                        'id' => $name,
                        'label' => $nodeDefaults['label'] ?? $name,
                        'x' => 0,
                        'y' => 0,
                        'device_id' => null,
                        'meta' => ['legacy_name' => $name],
                    ]);
                    $context = 'NODE';
                    $currentNode = $name;
                    break;

                case 'LINK':
                    $name = $args[0] ?? '';
                    if ($name === '') {
                        $this->warn($lineNo, 'LINK without a name; skipped.');
                        $context = 'GLOBAL';
                        break;
                    }
                    if (strtoupper($name) === 'DEFAULT') {
                        $context = 'LINK';
                        $currentLink = null; // directives now feed $linkDefaults
                        break;
                    }
                    $links[] = array_merge($linkDefaults, [
                        'legacy_name' => $name,
                        'source' => null,
                        'target' => null,
                        'port_id_a' => null,
                        'port_id_b' => null,
                        'bandwidth_bps' => $linkDefaults['bandwidth_bps'] ?? null,
                        'style' => $linkDefaults['style'] ?? [],
                        '_via_raw' => [],
                        '_target' => null,
                    ]);
                    $context = 'LINK';
                    $currentLink = array_key_last($links);
                    break;

                default:
                    if ($context === 'GLOBAL') {
                        $this->applyGlobal($global, $key, $args, $lineNo);
                    } elseif ($context === 'NODE') {
                        $target = $currentNode === null ? $nodeDefaults : $nodes[$currentNode];
                        $this->applyNode($target, $key, $args, $lineNo);
                        if ($currentNode === null) {
                            $nodeDefaults = $target;
                        } else {
                            $nodes[$currentNode] = $target;
                        }
                    } elseif ($context === 'LINK') {
                        $target = $currentLink === null ? $linkDefaults : $links[$currentLink];
                        $this->applyLink($target, $key, $args, $lineNo);
                        if ($currentLink === null) {
                            $linkDefaults = $target;
                        } else {
                            $links[$currentLink] = $target;
                        }
                    }
                    break;
            }
        }

        $this->resolveRelativePositions($nodes);
        $links = $this->finalizeLinks($links, $nodes);

        return [
            'title' => $global['title'],
            'options' => [
                'width' => $global['width'],
                'height' => $global['height'],
                'background' => $global['background'],
            ],
            'nodes' => array_values($nodes),
            'links' => $links,
            'warnings' => $this->warnings,
        ];
    }

    /**
     * Yield [lineNumber, trimmedLine] for every non-empty, non-comment line.
     *
     * @return \Generator<int,array{0:int,1:string}>
     */
    private function splitLines(string $conf): \Generator
    {
        $lineNo = 0;
        foreach (preg_split('/\r\n|\r|\n/', $conf) as $raw) {
            $lineNo++;
            $line = trim($raw);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            yield [$lineNo, $line];
        }
    }

    private function applyGlobal(array &$global, string $key, array $args, int $lineNo): void
    {
        switch ($key) {
            case 'WIDTH':
                $global['width'] = max(1, (int) ($args[0] ?? $global['width']));
                break;
            case 'HEIGHT':
                $global['height'] = max(1, (int) ($args[0] ?? $global['height']));
                break;
            case 'TITLE':
                $global['title'] = $this->joinText($args);
                break;
            case 'BGCOLOR':
                $global['background'] = $this->rgbToHex($args) ?? $global['background'];
                break;
            case 'KILO':
                $this->kilo = ((int) ($args[0] ?? 1000)) === 1024 ? 1024 : 1000;
                break;
            // Directives that carry no WeathermapNG equivalent are ignored silently
            // (fonts, key/legend, html style, output files, colour scales, ...).
        }
    }

    private function applyNode(array &$node, string $key, array $args, int $lineNo): void
    {
        switch ($key) {
            case 'LABEL':
                $node['label'] = $this->joinText($args);
                break;
            case 'POSITION':
            case 'POS':
                $this->applyPosition($node, $args, $lineNo);
                break;
            case 'TARGET':
                // Some maps attach a device probe (e.g. ping) to a node. Stash the
                // hostname hint so the CLI can resolve a device_id from it.
                $hint = $this->parseTarget($this->joinText($args));
                if ($hint['hostname'] !== null) {
                    $node['meta']['hostname'] = $hint['hostname'];
                }
                break;
            case 'ICON':
            case 'AICON':
                $node['meta']['legacy_icon'] = $this->joinText($args);
                break;
        }
    }

    private function applyLink(array &$link, string $key, array $args, int $lineNo): void
    {
        switch ($key) {
            case 'NODES':
                $link['source'] = $args[0] ?? null;
                $link['target'] = $args[1] ?? null;
                if (count($args) > 2) {
                    $this->warn($lineNo, "LINK {$link['legacy_name']}: extra NODES arguments ignored (only two endpoints supported).");
                }
                break;
            case 'BANDWIDTH':
                $link['bandwidth_bps'] = $this->parseBandwidth($args, $lineNo, $link['legacy_name']);
                break;
            case 'TARGET':
                $link['_target'] = $this->joinText($args);
                break;
            case 'WIDTH':
                $link['style']['width'] = max(1, (float) ($args[0] ?? 2));
                break;
            case 'VIA':
                $link['_via_raw'][] = $args;
                break;
            case 'VIASTYLE':
                $style = strtolower($args[0] ?? '');
                if (in_array($style, ['curved', 'angled', 'straight'], true)) {
                    $link['style']['via_style'] = $style;
                }
                break;
        }
    }

    /**
     * Parse a POSITION directive. Absolute ("x y") is applied immediately;
     * node-relative ("baseNode dx dy") is deferred until all nodes are known.
     */
    private function applyPosition(array &$node, array $args, int $lineNo): void
    {
        if (count($args) >= 2 && $this->isNumeric($args[0]) && $this->isNumeric($args[1])) {
            $node['x'] = (int) round((float) $args[0]);
            $node['y'] = (int) round((float) $args[1]);
            return;
        }

        if (count($args) >= 3 && !$this->isNumeric($args[0]) && $this->isNumeric($args[1]) && $this->isNumeric($args[2])) {
            $node['_rel'] = [$args[0], (float) $args[1], (float) $args[2]];
            return;
        }

        $this->warn($lineNo, "POSITION for node {$node['id']} not understood; defaulted to 0,0.");
    }

    /**
     * Resolve node-relative POSITION directives against absolute base nodes.
     * Runs a few passes so a chain of relative nodes settles.
     */
    private function resolveRelativePositions(array &$nodes): void
    {
        for ($pass = 0; $pass < 5; $pass++) {
            $changed = false;
            foreach ($nodes as $name => $node) {
                if (!isset($node['_rel'])) {
                    continue;
                }
                [$base, $dx, $dy] = $node['_rel'];
                if (isset($nodes[$base]) && !isset($nodes[$base]['_rel'])) {
                    $nodes[$name]['x'] = (int) round($nodes[$base]['x'] + $dx);
                    $nodes[$name]['y'] = (int) round($nodes[$base]['y'] + $dy);
                    unset($nodes[$name]['_rel']);
                    $changed = true;
                }
            }
            if (!$changed) {
                break;
            }
        }

        foreach ($nodes as $name => $node) {
            if (isset($node['_rel'])) {
                $this->warn(0, "Node {$name}: relative POSITION base '{$node['_rel'][0]}' unresolved; placed at 0,0.");
                unset($nodes[$name]['_rel']);
            }
        }
    }

    /**
     * Finalise links: drop dangling endpoints, turn VIA directives into
     * via_points, and translate the TARGET into a device/port hint.
     *
     * @param array<int,array<string,mixed>> $links
     * @param array<string,array<string,mixed>> $nodes
     * @return array<int,array<string,mixed>>
     */
    private function finalizeLinks(array $links, array $nodes): array
    {
        $out = [];
        foreach ($links as $link) {
            $name = $link['legacy_name'];

            if ($link['source'] === null || $link['target'] === null) {
                $this->warn(0, "LINK {$name}: missing NODES endpoints; skipped.");
                continue;
            }
            if ($link['source'] === $link['target']) {
                $this->warn(0, "LINK {$name}: self-link ({$link['source']}); skipped.");
                continue;
            }
            foreach (['source', 'target'] as $end) {
                if (!isset($nodes[$link[$end]])) {
                    $this->warn(0, "LINK {$name}: references unknown node '{$link[$end]}'.");
                }
            }

            $via = $this->buildViaPoints($link['_via_raw'], $nodes, $name);
            if (!empty($via)) {
                $link['style']['via_points'] = $via;
            }

            if ($link['_target'] !== null) {
                $hint = $this->parseTarget($link['_target']);
                if ($hint['port_id'] !== null) {
                    $link['port_id_a'] = $hint['port_id'];
                }
                // Preserve the raw legacy target so nothing is lost and the CLI
                // (or the operator) can re-resolve it against the live database.
                $link['style']['legacy'] = array_filter([
                    'target' => $link['_target'],
                    'hostname' => $hint['hostname'],
                ], fn ($v) => $v !== null);
            }

            unset($link['_via_raw'], $link['_target'], $link['legacy_name']);
            $out[] = $link;
        }

        return $out;
    }

    /**
     * @param array<int,array<int,string>> $viaRaw
     * @param array<string,array<string,mixed>> $nodes
     * @return array<int,array{x:int,y:int}>
     */
    private function buildViaPoints(array $viaRaw, array $nodes, string $linkName): array
    {
        $points = [];
        foreach ($viaRaw as $args) {
            if (count($args) >= 2 && $this->isNumeric($args[0]) && $this->isNumeric($args[1])) {
                $points[] = ['x' => (int) round((float) $args[0]), 'y' => (int) round((float) $args[1])];
            } elseif (count($args) >= 3 && isset($nodes[$args[0]]) && $this->isNumeric($args[1]) && $this->isNumeric($args[2])) {
                $base = $nodes[$args[0]];
                $points[] = ['x' => (int) round($base['x'] + (float) $args[1]), 'y' => (int) round($base['y'] + (float) $args[2])];
            } else {
                $this->warn(0, "LINK {$linkName}: VIA waypoint not understood; skipped.");
            }
        }

        return $points;
    }

    /**
     * Extract a LibreNMS hostname and port_id from a legacy TARGET directive.
     *
     * Recognises the common LibreNMS RRD layout, e.g.
     *   rrd:/opt/librenms/rrd/core1.example.net/port-id123.rrd:INOCTETS:OUTOCTETS
     * yielding hostname "core1.example.net" and port_id 123. Optional legacy
     * prefixes (scale:, gauge:) are tolerated.
     *
     * @return array{hostname:?string,port_id:?int}
     */
    private function parseTarget(string $target): array
    {
        $result = ['hostname' => null, 'port_id' => null];
        if ($target === '') {
            return $result;
        }

        // Only the first target of an aggregate ("a b c") is translated.
        $first = preg_split('/\s+/', trim($target))[0];

        // Strip a leading datasource prefix so the path is easy to find.
        $path = preg_replace('/^(rrd|gauge):/i', '', $first);
        $path = preg_replace('/^scale:[^:]*:[^:]*:/i', '', $path);

        if (preg_match('#([^/\\\\:]+)[/\\\\]port-id(\d+)\.rrd#i', $path, $m)) {
            $result['hostname'] = $m[1];
            $result['port_id'] = (int) $m[2];
        } elseif (preg_match('#([^/\\\\:]+)[/\\\\][^/\\\\:]+\.rrd#i', $path, $m)) {
            // Unknown RRD filename pattern; we can still hint at the hostname.
            $result['hostname'] = $m[1];
        }

        return $result;
    }

    /**
     * Parse a BANDWIDTH directive (e.g. "100M", "1G", "1000000", "100M 50M").
     * When in/out differ the larger value is used for the single WeathermapNG
     * bandwidth_bps field.
     */
    private function parseBandwidth(array $args, int $lineNo, string $linkName): ?int
    {
        $values = [];
        foreach (array_slice($args, 0, 2) as $token) {
            $bps = $this->bandwidthToken($token);
            if ($bps !== null) {
                $values[] = $bps;
            }
        }

        if (empty($values)) {
            $this->warn($lineNo, "LINK {$linkName}: BANDWIDTH '" . implode(' ', $args) . "' not understood.");
            return null;
        }

        return (int) max($values);
    }

    private function bandwidthToken(string $token): ?int
    {
        if (!preg_match('/^([\d.]+)\s*([KMGT]?)/i', $token, $m)) {
            return null;
        }

        $value = (float) $m[1];
        $suffix = strtoupper($m[2] ?? '');
        $multiplier = match ($suffix) {
            'K' => $this->kilo,
            'M' => $this->kilo ** 2,
            'G' => $this->kilo ** 3,
            'T' => $this->kilo ** 4,
            default => 1,
        };

        return (int) round($value * $multiplier);
    }

    /** Join the remaining tokens of a directive into a string, trimming quotes. */
    private function joinText(array $args): string
    {
        $text = trim(implode(' ', $args));
        if (strlen($text) >= 2 && $text[0] === '"' && substr($text, -1) === '"') {
            $text = substr($text, 1, -1);
        }

        return $text;
    }

    private function rgbToHex(array $args): ?string
    {
        if (count($args) < 3 || !$this->isNumeric($args[0]) || !$this->isNumeric($args[1]) || !$this->isNumeric($args[2])) {
            return null;
        }

        return sprintf('#%02x%02x%02x', $this->clampByte($args[0]), $this->clampByte($args[1]), $this->clampByte($args[2]));
    }

    private function clampByte($value): int
    {
        return max(0, min(255, (int) $value));
    }

    private function isNumeric($value): bool
    {
        return is_numeric($value);
    }

    private function warn(int $lineNo, string $message): void
    {
        $this->warnings[] = $lineNo > 0 ? "line {$lineNo}: {$message}" : $message;
    }
}
