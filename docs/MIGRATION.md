# Migrating from the legacy Weathermap plugin

WeathermapNG can import maps from the classic
[librenms-plugins/Weathermap](https://github.com/librenms-plugins/Weathermap)
plugin (a fork of PHP Network Weathermap 0.98a). A CLI converter translates a
legacy `.conf` file into the JSON format WeathermapNG's importer understands.

## Quick start

```bash
cd /opt/librenms/html/plugins/WeathermapNG

# 1. Convert a legacy config to WeathermapNG import JSON
php bin/convert-legacy-map.php /opt/librenms/html/plugins/Weathermap/configs/mymap.conf \
    --out mymap.json --resolve

# 2. Import mymap.json through the editor:
#    Open the plugin -> Import -> choose mymap.json, give the map a name/title.
```

Or POST it to the import endpoint (admin session required):

```bash
curl -X POST https://your-librenms/plugin/WeathermapNG/api/import \
     -H "X-CSRF-TOKEN: <token>" \
     -F "file=@mymap.json" \
     -F "name=core-network" \
     -F "title=Core Network"
```

## What the converter translates

| Legacy directive            | WeathermapNG result                                  |
|-----------------------------|------------------------------------------------------|
| `WIDTH` / `HEIGHT` (global) | `options.width` / `options.height`                   |
| `TITLE`                     | Suggested map title (printed; you set it on import)  |
| `BGCOLOR r g b`             | `options.background` (hex)                            |
| `KILO 1024`                 | Binary bandwidth multipliers (default is 1000)       |
| `NODE` + `LABEL`            | Node with label                                      |
| `POSITION x y`              | Node `x` / `y` (absolute)                            |
| `POSITION base dx dy`       | Node position relative to another node               |
| `LINK` + `NODES a b`        | Link source/target                                   |
| `BANDWIDTH 10G` (or `a b`)  | `bandwidth_bps` (larger of the two when in/out given)|
| `TARGET rrd:.../port-idNN.rrd:...` | `port_id_a` + hostname hint                   |
| `WIDTH n` (in a LINK)       | `style.width`                                        |
| `VIA x y` / `VIA base dx dy`| `style.via_points`                                   |
| `VIASTYLE curved\|angled`   | `style.via_style`                                    |
| `NODE/LINK DEFAULT` blocks  | Applied as defaults to subsequent nodes/links        |

Anything without a WeathermapNG equivalent (colour gradient scales, icons,
fonts, legend/key positioning, HTML output settings) is **not** translated;
the converter reports these as warnings so you can redo them in the editor.

## Options

| Flag           | Effect                                                                 |
|----------------|-----------------------------------------------------------------------|
| `--out <file>` | Write JSON to a file instead of stdout.                               |
| `--resolve`    | Bootstrap LibreNMS and resolve hostnames to `device_id`, and validate `port_id` values against the live database. Run this on the LibreNMS host. |
| `--no-ports`   | Do not emit legacy `port_id` references (wire ports up in the editor). |
| `--pretty`     | Pretty-print the JSON.                                                |

## Things to check after importing

Legacy Weathermap and WeathermapNG model links differently, so a few items
need a human eye:

- **One port per link.** The legacy `TARGET` measures a single RRD (in/out on
  the same interface), so only the **source-side** port (`port_id_a`) is
  populated. If you want both directions tracked independently, add the
  far-end port in the link editor.
- **Device links.** Without `--resolve`, `device_id` is left `null` and the
  original hostname is stored under the node's `meta.hostname`. Either re-run
  with `--resolve` on the LibreNMS host, or attach each device in the editor.
- **Port IDs across instances.** When migrating on the **same** LibreNMS
  instance, the legacy `port-id<NN>.rrd` IDs are still valid and are kept as-is.
  When migrating to a **different** instance those IDs won't match — use
  `--resolve` (which clears stale IDs) or `--no-ports`, then re-link ports.
- **Styling.** Colour thresholds, icons, and fonts from the legacy map are not
  carried over; set per-map default styles in the editor instead.

The raw legacy `TARGET` string is preserved under each link's
`style.legacy.target`, so nothing is lost if you need to re-resolve later.
