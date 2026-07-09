#!/usr/bin/env php
<?php
/**
 * WeathermapNG — Legacy Weathermap Converter
 *
 * Converts a classic PHP Network Weathermap configuration (as used by the
 * old librenms-plugins/Weathermap plugin) into a WeathermapNG import JSON
 * file. The resulting file can be uploaded through the editor's "Import"
 * button or POSTed to /plugin/WeathermapNG/api/import.
 *
 * Usage:
 *   php bin/convert-legacy-map.php <legacy.conf> [options]
 *
 * Options:
 *   --out <file.json>   Write JSON here instead of stdout.
 *   --resolve           Bootstrap LibreNMS and resolve legacy hostnames to
 *                       device_id and validate RRD port_id values against the
 *                       live database. Without this flag the JSON keeps the
 *                       raw legacy port_ids (fine when migrating on the SAME
 *                       LibreNMS instance) and leaves device_id null.
 *   --no-ports          Do not emit the legacy port_id references at all
 *                       (wire ports up by hand in the editor afterwards).
 *   --pretty            Pretty-print the JSON (default is compact).
 *   -h, --help          Show this help.
 *
 * Notes:
 *   * Legacy weathermap measures ONE port per link (in/out on the same RRD),
 *     so only port_id_a is populated. Add the far-end port in the editor if
 *     you want both directions tracked independently.
 *   * The map name/title are chosen when you import; the converter prints a
 *     suggested title taken from the legacy TITLE directive.
 */

// ---------------------------------------------------------------------------
// Argument parsing
// ---------------------------------------------------------------------------
$argvCopy = $argv;
array_shift($argvCopy);

$options = ['out' => null, 'resolve' => false, 'no-ports' => false, 'pretty' => false];
$inputFile = null;

while (($arg = array_shift($argvCopy)) !== null) {
    switch ($arg) {
        case '-h':
        case '--help':
            fwrite(STDOUT, describeUsage());
            exit(0);
        case '--out':
            $options['out'] = array_shift($argvCopy);
            break;
        case '--resolve':
            $options['resolve'] = true;
            break;
        case '--no-ports':
            $options['no-ports'] = true;
            break;
        case '--pretty':
            $options['pretty'] = true;
            break;
        default:
            if (str_starts_with($arg, '--out=')) {
                $options['out'] = substr($arg, 6);
            } elseif ($inputFile === null) {
                $inputFile = $arg;
            } else {
                fwrite(STDERR, "Unexpected argument: {$arg}\n");
                exit(2);
            }
    }
}

if ($inputFile === null) {
    fwrite(STDERR, describeUsage());
    exit(2);
}
if (!is_readable($inputFile)) {
    fwrite(STDERR, "Cannot read input file: {$inputFile}\n");
    exit(2);
}

// ---------------------------------------------------------------------------
// Load the converter (plugin autoloader, or a direct require as a fallback)
// ---------------------------------------------------------------------------
$autoload = __DIR__ . '/../vendor/autoload.php';
if (file_exists($autoload)) {
    require $autoload;
}
if (!class_exists(\LibreNMS\Plugins\WeathermapNG\Services\LegacyMapConverter::class)) {
    require __DIR__ . '/../src/Services/LegacyMapConverter.php';
}

use LibreNMS\Plugins\WeathermapNG\Services\LegacyMapConverter;

$conf = file_get_contents($inputFile);
$converter = new LegacyMapConverter();
$result = $converter->convert($conf);

// ---------------------------------------------------------------------------
// Optional: resolve device_id / validate port_id against a live LibreNMS DB
// ---------------------------------------------------------------------------
if ($options['resolve']) {
    if (!bootstrapLibreNMS()) {
        fwrite(STDERR, "WARNING: --resolve requested but LibreNMS bootstrap failed; emitting unresolved JSON.\n");
    } else {
        resolveAgainstDatabase($result);
    }
}

if ($options['no-ports']) {
    foreach ($result['links'] as &$link) {
        $link['port_id_a'] = null;
        $link['port_id_b'] = null;
    }
    unset($link);
}

// ---------------------------------------------------------------------------
// Emit the import JSON (only the keys the importer consumes)
// ---------------------------------------------------------------------------
$payload = [
    'options' => $result['options'],
    'nodes' => $result['nodes'],
    'links' => $result['links'],
];
if (!empty($result['title'])) {
    $payload['title'] = $result['title']; // informational; importer takes title from the form
}

$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | ($options['pretty'] ? JSON_PRETTY_PRINT : 0);
$json = json_encode($payload, $flags);

if ($options['out'] !== null) {
    if (file_put_contents($options['out'], $json) === false) {
        fwrite(STDERR, "Failed to write output file: {$options['out']}\n");
        exit(1);
    }
    fwrite(STDERR, "Wrote {$options['out']}\n");
} else {
    fwrite(STDOUT, $json . "\n");
}

// ---------------------------------------------------------------------------
// Summary (always to stderr so stdout stays clean for piping)
// ---------------------------------------------------------------------------
printSummary($result, $inputFile);
exit(0);

// ===========================================================================
// Helpers
// ===========================================================================

function describeUsage(): string
{
    return <<<TXT
WeathermapNG legacy converter

Usage:
  php bin/convert-legacy-map.php <legacy.conf> [--out file.json] [--resolve]
                                 [--no-ports] [--pretty]

Converts a classic PHP Weathermap .conf into WeathermapNG import JSON.
Import the result via the editor's Import button or POST /api/import.

TXT;
}

function printSummary(array $result, string $inputFile): void
{
    $nodeCount = count($result['nodes']);
    $linkCount = count($result['links']);
    fwrite(STDERR, "\nConverted {$inputFile}: {$nodeCount} node(s), {$linkCount} link(s).\n");

    if (!empty($result['title'])) {
        fwrite(STDERR, "Suggested title: {$result['title']}\n");
    }

    if (!empty($result['warnings'])) {
        fwrite(STDERR, "\n" . count($result['warnings']) . " warning(s):\n");
        foreach ($result['warnings'] as $warning) {
            fwrite(STDERR, "  - {$warning}\n");
        }
    }

    $unresolvedDevices = 0;
    foreach ($result['nodes'] as $node) {
        if (($node['device_id'] ?? null) === null && isset($node['meta']['hostname'])) {
            $unresolvedDevices++;
        }
    }
    if ($unresolvedDevices > 0) {
        fwrite(STDERR, "\n{$unresolvedDevices} node(s) have a legacy hostname hint but no device_id.\n");
        fwrite(STDERR, "Re-run with --resolve on the LibreNMS host, or link devices in the editor.\n");
    }
}

/**
 * Bootstrap the LibreNMS Laravel application so Eloquent/DB is available.
 * Mirrors the discovery logic used by bin/map-poller.php.
 */
function bootstrapLibreNMS(): bool
{
    $candidates = [
        getenv('LIBRENMS_PATH') ? rtrim(getenv('LIBRENMS_PATH'), '/') . '/bootstrap/app.php' : null,
        '/opt/librenms/bootstrap/app.php',
        __DIR__ . '/../../../../bootstrap/app.php',
    ];

    foreach (array_filter($candidates) as $bootstrap) {
        if (!file_exists($bootstrap)) {
            continue;
        }
        $vendor = dirname($bootstrap) . '/vendor/autoload.php';
        if (file_exists($vendor)) {
            require $vendor;
        }
        try {
            $app = require $bootstrap;
            $kernel = $app->make(\Illuminate\Contracts\Console\Kernel::class);
            $kernel->bootstrap();
            return class_exists(\Illuminate\Support\Facades\DB::class);
        } catch (\Throwable $e) {
            fwrite(STDERR, "LibreNMS bootstrap error: {$e->getMessage()}\n");
            return false;
        }
    }

    return false;
}

/**
 * Fill node device_id from the hostname hint and validate/repair link port_id
 * values against the live LibreNMS database. Best-effort: anything that cannot
 * be resolved is left null and reported.
 */
function resolveAgainstDatabase(array &$result): void
{
    $db = \Illuminate\Support\Facades\DB::class;

    // Resolve devices by hostname or sysName.
    foreach ($result['nodes'] as &$node) {
        $hostname = $node['meta']['hostname'] ?? null;
        if ($hostname === null || $node['device_id'] !== null) {
            continue;
        }
        try {
            $device = $db::table('devices')
                ->where('hostname', $hostname)
                ->orWhere('sysName', $hostname)
                ->first(['device_id']);
            if ($device) {
                $node['device_id'] = (int) $device->device_id;
            } else {
                $result['warnings'][] = "Device '{$hostname}' not found for node {$node['id']}.";
            }
        } catch (\Throwable $e) {
            $result['warnings'][] = "Device lookup failed for '{$hostname}': {$e->getMessage()}";
        }
    }
    unset($node);

    // Validate port_id references still exist.
    foreach ($result['links'] as &$link) {
        $portId = $link['port_id_a'] ?? null;
        if ($portId === null) {
            continue;
        }
        try {
            $exists = $db::table('ports')->where('port_id', $portId)->exists();
            if (!$exists) {
                $legacy = $link['style']['legacy']['target'] ?? "port {$portId}";
                $result['warnings'][] = "Port {$portId} (from {$legacy}) no longer exists; cleared.";
                $link['port_id_a'] = null;
            }
        } catch (\Throwable $e) {
            $result['warnings'][] = "Port validation failed for {$portId}: {$e->getMessage()}";
        }
    }
    unset($link);
}
