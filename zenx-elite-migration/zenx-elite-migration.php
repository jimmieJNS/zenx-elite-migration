<?php
/**
 * zenX Elite Shipper migration script (standalone, separate from the
 * Elite package).
 *
 * Copies shipping configuration INTO zenX Elite Shipper tables from
 * either:
 *   - zenX Shipping tables (zenx_shipping_*), or
 *   - legacy Advanced Shipper tables (advshipper_*).
 *
 * Safety properties:
 *   - Source tables are only ever SELECTed (read-only source).
 *   - Dry-run is the default: no writes, no backup file.
 *   - --apply first writes a SQL backup of the Elite target tables
 *     (and the Elite custom-field setting) and refuses to continue
 *     if the backup cannot be written.
 *   - Idempotent: a migration ledger plus natural-key matching mean
 *     re-running inserts no duplicates. Existing Elite methods that
 *     are not part of the migration are never deleted.
 *   - Credential values (API keys, secrets, tokens, passwords,
 *     client ids, account/customer codes, maps keys) are never
 *     copied, printed, or included in the backup.
 *
 * Usage (from the store root, CLI only):
 *   php zenx-elite-migration.php                 # dry-run, auto source
 *   php zenx-elite-migration.php --source=zenx
 *   php zenx-elite-migration.php --source=advanced
 *   php zenx-elite-migration.php --source=both   # zenX first, then legacy
 *   php zenx-elite-migration.php --apply --backup-dir=/path/outside/webroot
 *
 * Options:
 *   --store-root=PATH     Zen Cart root (default: script dir / cwd)
 *   --language-id=N       Title language for legacy titles (default 1)
 *   --replace-selections  On apply, replace selections of migrated
 *                         methods instead of merging (backup covers it)
 *   --json                Machine-readable report
 *
 * Exit codes: 0 ok, 1 usage/environment error, 2 nothing to migrate.
 */

declare(strict_types=1);
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }


const ZEM_VERSION = '1.0.0';

/* ------------------------------------------------------------------ */
/* Small helpers                                                       */
/* ------------------------------------------------------------------ */

function zem_s($v): string
{
    return trim((string)($v ?? ''));
}

function zem_i($v): int
{
    return (int)($v ?? 0);
}

function zem_f($v): float
{
    return (float)($v ?? 0);
}

function zem_truthy($v): bool
{
    if (is_bool($v)) {
        return $v;
    }
    $s = strtolower(zem_s($v));
    return in_array($s, ['1', 'true', 'yes', 'on'], true);
}

/** Rate-table flag rename: the freight flag is named "freight". */
function zem_rate_table(string $table): string
{
    return str_replace(':freightquote', ':freight', $table);
}

/** Recursively strip credential-looking keys from a config array. */
function zem_strip_secrets(array $in, int &$stripped): array
{
    $out = [];
    foreach ($in as $k => $v) {
        if (preg_match('/(secret|password|passwd|token|api_?key|client_?id|'
            . 'client_?secret|credential|account_?number|shipper_?number|'
            . 'customer_?code|maps_?key|private_?key)/i', (string)$k)) {
            $stripped++;
            continue;
        }
        $out[$k] = is_array($v) ? zem_strip_secrets($v, $stripped) : $v;
    }
    return $out;
}

function zem_canonical($v)
{
    if (is_array($v)) {
        $isList = array_keys($v) === range(0, count($v) - 1);
        if (!$isList) {
            ksort($v);
        }
        return array_map('zem_canonical', $v);
    }
    if (is_float($v)) {
        return round($v, 6);
    }
    return $v;
}

function zem_fingerprint(array $bundle): string
{
    $copy = $bundle;
    unset($copy['warnings']);
    return hash('sha256', json_encode(zem_canonical($copy),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/* ------------------------------------------------------------------ */
/* Source bundle builders (pure: rows in, normalized bundle out)       */
/*                                                                     */
/* Bundle shape:                                                       */
/*   source, custom_field_name, warnings[],                            */
/*   methods[]: identity, source_ref, fields{}, regions[],             */
/*              selections[], carriers[]                               */
/*   boxes[], postcode_geo[]                                           */
/* Carrier region_key is the source region number (0 = all regions).   */
/* ------------------------------------------------------------------ */

function zem_method_fields(array $row): array
{
    $fields = [];
    foreach (['admin_title', 'method_title', 'enabled', 'sort_order',
              'fallover', 'availability_mode', 'availability_start',
              'availability_end', 'weekly_start_day', 'weekly_start_time',
              'weekly_cutoff_day', 'weekly_cutoff_time', 'usage_limit',
              'shipping_mode', 'shipping_datetime', 'weekly_shipping_day',
              'weekly_shipping_time', 'weeks_to_show', 'source_city',
              'source_state', 'source_postcode', 'processing_days',
              'show_package_size', 'show_processing_days'] as $col) {
        if (array_key_exists($col, $row)) {
            $fields[$col] = $row[$col];
        }
    }
    return $fields;
}

function zem_region_fields(array $row): array
{
    $fields = [];
    foreach (['region', 'region_title', 'countries_postcodes',
              'table_of_rates', 'sort_order', 'admin_title',
              'definition_type', 'distance', 'distance_unit',
              'tax_class_id', 'rates_include_tax', 'limit_inclusivity',
              'price_includes_tax', 'max_package_weight',
              'packaging_weights', 'surcharge', 'surcharge_title',
              'source_country', 'source_city', 'source_state',
              'source_postcode'] as $col) {
        if (array_key_exists($col, $row)) {
            $fields[$col] = $row[$col];
        }
    }
    if (isset($fields['table_of_rates'])) {
        $fields['table_of_rates'] = zem_rate_table((string)$fields['table_of_rates']);
    }
    return $fields;
}

function zem_carrier_from_row(array $row, int &$stripped): array
{
    $config = [];
    if (!empty($row['config_json'])) {
        $decoded = json_decode((string)$row['config_json'], true);
        if (is_array($decoded)) {
            $config = zem_strip_secrets($decoded, $stripped);
        }
    }
    $carrier = strtolower(zem_s($row['carrier'] ?? ''));
    if ($carrier === 'freightquote') {
        $carrier = 'freight';
    }
    return [
        'carrier' => $carrier,
        'region_key' => zem_i($row['region_ref'] ?? 0),
        'region_is_row_id' => true,
        'services' => zem_s($row['services'] ?? ''),
        'processing_days' => zem_i($row['processing_days'] ?? 0),
        'source_city' => zem_s($row['source_city'] ?? ''),
        'source_state' => strtoupper(zem_s($row['source_state'] ?? '')),
        'source_postcode' => zem_s($row['source_postcode'] ?? ''),
        'config' => $config,
    ];
}

/**
 * zenX Shipping rows -> bundle.
 * $tables keys: methods, regions, tag_methods, carrier_configs,
 * origins, processing, boxes, method_selections, postcode_geo.
 * $opts: products_has_shipping_column (bool)
 */
function zem_bundle_from_zenx(array $tables, array $opts = []): array
{
    $warnings = [];
    $stripped = 0;
    $methods = [];
    foreach (($tables['methods'] ?? []) as $row) {
        $ref = zem_i($row['method_ref'] ?? 0);
        if ($ref <= 0) {
            continue;
        }
        $methods[$ref] = [
            'identity' => 'zenx:' . $ref,
            'source_ref' => $ref,
            'fields' => zem_method_fields($row),
            'regions' => [],
            'selections' => [],
            'carriers' => [],
        ];
    }
    // Regions. Keep a source region row id -> region number map so
    // carrier region_ref (a row id in Elite/zenX) can be resolved.
    $regionNumberById = [];
    foreach (($tables['regions'] ?? []) as $row) {
        $ref = zem_i($row['method_ref'] ?? 0);
        if (!isset($methods[$ref])) {
            $warnings[] = 'zenX region for unknown method ' . $ref . ' skipped.';
            continue;
        }
        $fields = zem_region_fields($row);
        if (zem_s($row['address'] ?? '') !== ''
            && zem_s($fields['admin_title'] ?? '') === '') {
            // Pickup street address: Elite has no region address
            // column; keep it visible in the region admin title.
            $fields['admin_title'] = zem_s($row['address']);
            $warnings[] = 'zenX region address for method ' . $ref
                . ' kept in region admin title (check pickup title).';
        }
        $methods[$ref]['regions'][] = $fields;
        if (zem_i($row['id'] ?? 0) > 0) {
            $regionNumberById[zem_i($row['id'])] = zem_i($row['region'] ?? 0);
        }
    }
    foreach (($tables['method_selections'] ?? []) as $row) {
        $ref = zem_i($row['method_ref'] ?? 0);
        if (!isset($methods[$ref])) {
            continue;
        }
        $methods[$ref]['selections'][] = [
            'selection_type' => zem_s($row['selection_type'] ?? ''),
            'selection_id' => zem_i($row['selection_id'] ?? 0),
            'selection_value' => zem_s($row['selection_value'] ?? ''),
            'attributes_json' => zem_s($row['attributes_json'] ?? ''),
        ];
    }
    // Tag links -> custom-field selections (field "Shipping").
    $customField = '';
    $tagMethods = $tables['tag_methods'] ?? [];
    if ($tagMethods !== []) {
        if (!empty($opts['products_has_shipping_column'])) {
            $customField = 'Shipping';
            foreach ($tagMethods as $row) {
                $ref = zem_i($row['method_ref'] ?? 0);
                $tag = zem_s($row['tag'] ?? '');
                if ($tag === '' || !isset($methods[$ref])) {
                    continue;
                }
                $methods[$ref]['selections'][] = [
                    'selection_type' => 'custom_field',
                    'selection_id' => 0,
                    'selection_value' => $tag,
                    'attributes_json' => '',
                ];
            }
        } else {
            $warnings[] = 'zenX tag links found but products.Shipping '
                . 'column is missing; tag selections not migrated.';
        }
    }
    foreach (($tables['carrier_configs'] ?? []) as $row) {
        $ref = zem_i($row['method_ref'] ?? 0);
        if (!isset($methods[$ref])) {
            continue;
        }
        $carrier = zem_carrier_from_row($row, $stripped);
        // Resolve row-id region_ref to a region number.
        if ($carrier['region_key'] > 0) {
            $carrier['region_key'] = $regionNumberById[$carrier['region_key']] ?? 0;
        }
        $carrier['region_is_row_id'] = false;
        $methods[$ref]['carriers'][] = $carrier;
    }
    // Origins: fill blank method source from the tag's origin.
    $origins = [];
    foreach (($tables['origins'] ?? []) as $row) {
        $origins[zem_s($row['tag'] ?? '')] = $row;
    }
    foreach ($tagMethods as $row) {
        $ref = zem_i($row['method_ref'] ?? 0);
        $tag = zem_s($row['tag'] ?? '');
        if (!isset($methods[$ref], $origins[$tag])) {
            continue;
        }
        $o = $origins[$tag];
        foreach (['source_city' => 'city', 'source_state' => 'state',
                  'source_postcode' => 'postcode'] as $dst => $src) {
            if (zem_s($methods[$ref]['fields'][$dst] ?? '') === ''
                && zem_s($o[$src] ?? '') !== '') {
                $methods[$ref]['fields'][$dst] = $dst === 'source_state'
                    ? strtoupper(zem_s($o[$src])) : zem_s($o[$src]);
            }
        }
    }
    // Processing days per tag/carrier -> method processing_days.
    $tagToRefs = [];
    foreach ($tagMethods as $row) {
        $tagToRefs[zem_s($row['tag'] ?? '')][] = zem_i($row['method_ref'] ?? 0);
    }
    foreach (($tables['processing'] ?? []) as $row) {
        foreach (($tagToRefs[zem_s($row['tag'] ?? '')] ?? []) as $ref) {
            if (!isset($methods[$ref])) {
                continue;
            }
            $days = zem_i($row['days'] ?? 0);
            if ($days > zem_i($methods[$ref]['fields']['processing_days'] ?? 0)) {
                $methods[$ref]['fields']['processing_days'] = $days;
            }
        }
    }
    zem_finish_methods($methods);
    if ($stripped > 0) {
        $warnings[] = $stripped . ' credential-looking config value(s) '
            . 'were not copied.';
    }
    return [
        'source' => 'zenx',
        'custom_field_name' => $customField,
        'warnings' => $warnings,
        'methods' => array_values($methods),
        'boxes' => zem_boxes($tables['boxes'] ?? []),
        'postcode_geo' => zem_geo($tables['postcode_geo'] ?? []),
    ];
}

function zem_boxes(array $rows): array
{
    $boxes = [];
    foreach ($rows as $row) {
        $length = zem_f($row['length'] ?? 0);
        $width = zem_f($row['width'] ?? 0);
        $height = zem_f($row['height'] ?? 0);
        $volume = zem_f($row['volume'] ?? 0);
        if ($volume <= 0) {
            $volume = $length * $width * $height;
        }
        $boxes[] = [
            'title' => zem_s($row['title'] ?? ''),
            'length' => $length, 'width' => $width, 'height' => $height,
            'weight' => zem_f($row['weight'] ?? 0),
            'volume' => $volume,
            'box_type' => zem_s($row['box_type'] ?? 'custom_box') ?: 'custom_box',
            'status' => zem_truthy($row['status'] ?? 1) ? 1 : 0,
        ];
    }
    return $boxes;
}

function zem_geo(array $rows): array
{
    $geo = [];
    foreach ($rows as $row) {
        $country = strtoupper(zem_s($row['country'] ?? ''));
        $prefix = zem_s($row['postcode_prefix'] ?? '');
        if ($country === '' || $prefix === '') {
            continue;
        }
        $geo[] = [
            'country' => $country,
            'postcode_prefix' => $prefix,
            'latitude' => zem_f($row['latitude'] ?? 0),
            'longitude' => zem_f($row['longitude'] ?? 0),
        ];
    }
    return $geo;
}

/** Fill blank method source / processing from its carriers. */
function zem_finish_methods(array &$methods): void
{
    foreach ($methods as &$method) {
        $maxDelay = zem_i($method['fields']['processing_days'] ?? 0);
        foreach ($method['carriers'] as $carrier) {
            $maxDelay = max($maxDelay, zem_i($carrier['processing_days'] ?? 0));
            if (zem_s($method['fields']['source_postcode'] ?? '') === ''
                && zem_s($carrier['source_postcode'] ?? '') !== '') {
                $method['fields']['source_city'] = $carrier['source_city'];
                $method['fields']['source_state'] = $carrier['source_state'];
                $method['fields']['source_postcode'] = $carrier['source_postcode'];
            }
        }
        if ($maxDelay > 0) {
            $method['fields']['processing_days'] = $maxDelay;
        }
        // Region source postcode mirrors the method source.
        foreach ($method['regions'] as &$region) {
            if (zem_s($region['source_postcode'] ?? '') === ''
                && zem_s($method['fields']['source_postcode'] ?? '') !== '') {
                $region['source_postcode'] = $method['fields']['source_postcode'];
                $region['source_city'] = $method['fields']['source_city'] ?? '';
                $region['source_state'] = $method['fields']['source_state'] ?? '';
            }
        }
        unset($region);
        // Dedupe selections.
        $seen = [];
        $method['selections'] = array_values(array_filter(
            $method['selections'],
            static function ($sel) use (&$seen) {
                $key = json_encode($sel);
                if (isset($seen[$key])) {
                    return false;
                }
                $seen[$key] = true;
                return true;
            }));
    }
    unset($method);
}

/**
 * Legacy Advanced Shipper rows -> bundle.
 * $tables keys are advshipper_* base names without prefix.
 * $opts: language_id, country_iso (countries_id => ISO2),
 *        product_attribute (products_attributes_id =>
 *                           [options_id, options_values_id])
 *
 * Numeric enum mapping (legacy schema): definition_method
 * 1 = address matching, 2 = geolocation; rate_limits_inc
 * 1 = inclusive, 2 = exclusive; select_products 1 = fallover
 * (all products), 2 = specific products.
 */
function zem_bundle_from_advanced(array $tables, array $opts = []): array
{
    $warnings = [];
    $languageId = zem_i($opts['language_id'] ?? 1) ?: 1;
    $countryIso = $opts['country_iso'] ?? [];
    $productAttribute = $opts['product_attribute'] ?? [];

    $configs = $tables['advshipper_configs'] ?? [];
    $customField = '';
    $defaultMethod = [];
    foreach ($configs as $cfg) {
        $cid = zem_i($cfg['config_id'] ?? 0);
        if ($customField === '' && zem_s($cfg['custom_product_field_name'] ?? '') !== '') {
            $customField = zem_s($cfg['custom_product_field_name']);
        }
        $defaultMethod[$cid] = zem_i($cfg['default_method'] ?? 0);
        if (zem_i($cfg['address_not_covered'] ?? 0) !== 0) {
            $warnings[] = 'Legacy address-not-covered behaviour (config '
                . $cid . ') has no Elite equivalent; check uncovered '
                . 'addresses after migrating.';
        }
    }

    $title = static function (array $rows) use ($languageId): array {
        $out = [];
        foreach ($rows as $row) {
            $key = zem_i($row['config_id'] ?? 0) . ':' . zem_i($row['method'] ?? 0)
                . ':' . zem_i($row['region'] ?? 0);
            $lang = zem_i($row['language_id'] ?? $languageId);
            if (!isset($out[$key]) || $lang === $languageId) {
                $out[$key] = zem_s($row['title'] ?? '');
            }
        }
        return $out;
    };
    $adminTitles = $title($tables['advshipper_method_admin_titles'] ?? []);
    $methodTitles = $title($tables['advshipper_method_titles'] ?? []);
    $regionTitles = $title($tables['advshipper_region_titles'] ?? []);
    $regionAdminTitles = $title($tables['advshipper_region_admin_titles'] ?? []);
    $surchargeTitles = $title($tables['advshipper_region_surcharge_titles'] ?? []);

    $methods = [];
    $keyOf = static fn($cid, $method) => $cid . ':' . $method;
    foreach (($tables['advshipper_method_configs'] ?? []) as $row) {
        $cid = zem_i($row['config_id'] ?? 0);
        $ref = zem_i($row['method'] ?? 0);
        if ($ref <= 0) {
            continue;
        }
        $key = $keyOf($cid, $ref);
        $fields = [
            'admin_title' => $adminTitles[$key . ':0'] ?? ('Method ' . $ref),
            'method_title' => $methodTitles[$key . ':0'] ?? '',
            'enabled' => zem_truthy($row['enabled'] ?? 1) ? 1 : 0,
            'fallover' => zem_i($row['select_products'] ?? 2) === 1 ? 1 : 0,
            'usage_limit' => zem_i($row['usage_limit'] ?? 0),
            'weeks_to_show' => max(1, zem_i(
                $row['availability_weekly_shipping_show_num_weeks'] ?? 1)),
        ];
        // Availability scheduling.
        $onceStart = zem_s($row['once_only_start_datetime'] ?? '');
        $onceEnd = zem_s($row['once_only_end_datetime'] ?? '');
        if (zem_truthy($row['availability_scheduling'] ?? 0)
            && ($onceStart !== '' || $onceEnd !== '')) {
            $fields['availability_mode'] = 'once';
            $fields['availability_start'] = $onceStart !== '' ? $onceStart : null;
            $fields['availability_end'] = $onceEnd !== '' ? $onceEnd : null;
        } elseif (zem_i($row['availability_recurring_mode'] ?? 0) > 1
            || zem_s($row['availability_weekly_start_time'] ?? '') !== ''
            || zem_s($row['availability_weekly_cutoff_time'] ?? '') !== '') {
            $fields['availability_mode'] = 'weekly';
            $fields['weekly_start_day'] = zem_i($row['availability_weekly_start_day'] ?? 0) ?: null;
            $fields['weekly_start_time'] = substr(zem_s($row['availability_weekly_start_time'] ?? ''), 0, 5);
            $fields['weekly_cutoff_day'] = zem_i($row['availability_weekly_cutoff_day'] ?? 0) ?: null;
            $fields['weekly_cutoff_time'] = substr(zem_s($row['availability_weekly_cutoff_time'] ?? ''), 0, 5);
        }
        // Shipping scheduling.
        $shipOnce = zem_s($row['once_only_shipping_datetime'] ?? '');
        if ($shipOnce !== '') {
            $fields['shipping_mode'] = 'once';
            $fields['shipping_datetime'] = $shipOnce;
        } elseif (zem_truthy($row['availability_weekly_shipping_scheduling'] ?? 0)
            && zem_i($row['availability_weekly_shipping_regular_weekday_day'] ?? 0) > 0) {
            $fields['shipping_mode'] = 'weekly';
            $fields['weekly_shipping_day'] = zem_i($row['availability_weekly_shipping_regular_weekday_day']);
            $fields['weekly_shipping_time'] = substr(zem_s(
                $row['availability_weekly_shipping_regular_weekday_time'] ?? ''), 0, 5);
        }
        if (zem_s($row['availability_stock'] ?? '') !== ''
            || zem_i($row['availability_dimensions'] ?? 0) !== 0) {
            $warnings[] = 'Legacy method ' . $ref . ' stock/dimension '
                . 'availability has no Elite equivalent; check it.';
        }
        $methods[$key] = [
            'identity' => 'advanced:' . $cid . ':' . $ref,
            'source_ref' => $ref,
            'fields' => $fields,
            'regions' => [],
            'selections' => [],
            'carriers' => [],
        ];
    }

    // Selections.
    $addSelection = static function ($cid, $ref, array $sel) use (&$methods, $keyOf): void {
        $key = $keyOf(zem_i($cid), zem_i($ref));
        if (isset($methods[$key])) {
            $methods[$key]['selections'][] = $sel;
        }
    };
    foreach (($tables['advshipper_method_categories'] ?? []) as $row) {
        $addSelection($row['config_id'] ?? 0, $row['method'] ?? 0, [
            'selection_type' => 'category',
            'selection_id' => zem_i($row['category_id'] ?? 0),
            'selection_value' => '', 'attributes_json' => '',
        ]);
    }
    foreach (($tables['advshipper_method_manufacturers'] ?? []) as $row) {
        $addSelection($row['config_id'] ?? 0, $row['method'] ?? 0, [
            'selection_type' => 'manufacturer',
            'selection_id' => zem_i($row['manufacturer_id'] ?? 0),
            'selection_value' => '', 'attributes_json' => '',
        ]);
    }
    foreach (($tables['advshipper_method_products'] ?? []) as $row) {
        $attrJson = '';
        $attrId = zem_i($row['product_attributes_id'] ?? 0);
        if ($attrId > 0) {
            if (isset($productAttribute[$attrId])) {
                [$oid, $vid] = $productAttribute[$attrId];
                $attrJson = json_encode([(int)$oid => (int)$vid]);
            } else {
                $warnings[] = 'Legacy product attribute ' . $attrId
                    . ' could not be resolved to an option/value pair; '
                    . 'product selection migrated without attributes.';
            }
        }
        $addSelection($row['config_id'] ?? 0, $row['method'] ?? 0, [
            'selection_type' => 'product',
            'selection_id' => zem_i($row['product_id'] ?? 0),
            'selection_value' => '', 'attributes_json' => $attrJson,
        ]);
    }
    foreach (($tables['advshipper_method_custom_product_field_values'] ?? []) as $row) {
        if (zem_s($row['field_value'] ?? '') === '') {
            continue;
        }
        $addSelection($row['config_id'] ?? 0, $row['method'] ?? 0, [
            'selection_type' => 'custom_field',
            'selection_id' => 0,
            'selection_value' => zem_s($row['field_value']),
            'attributes_json' => '',
        ]);
    }

    // Regions.
    foreach (($tables['advshipper_region_configs'] ?? []) as $row) {
        $cid = zem_i($row['config_id'] ?? 0);
        $ref = zem_i($row['method'] ?? 0);
        $region = zem_i($row['region'] ?? 0);
        $key = $keyOf($cid, $ref);
        if (!isset($methods[$key])) {
            $warnings[] = 'Legacy region for unknown method ' . $ref . ' skipped.';
            continue;
        }
        $tkey = $key . ':' . $region;
        $distance = zem_f($row['distance'] ?? 0);
        $definition = (zem_i($row['definition_method'] ?? 1) === 2 || $distance > 0)
            ? 'geolocation' : 'address';
        foreach (['countries_zones', 'countries_cities', 'countries_states'] as $col) {
            if (zem_s($row[$col] ?? '') !== '') {
                $warnings[] = 'Legacy region ' . $ref . '/' . $region . ' '
                    . $col . ' definition is not supported by Elite '
                    . 'address matching; re-define that region after '
                    . 'migrating (value kept in the migration report only).';
            }
        }
        $methods[$key]['regions'][] = [
            'region' => $region,
            'region_title' => $regionTitles[$tkey] ?? '',
            'admin_title' => $regionAdminTitles[$tkey] ?? '',
            'countries_postcodes' => zem_s($row['countries_postcodes'] ?? ''),
            'table_of_rates' => zem_rate_table(zem_s($row['table_of_rates'] ?? '')),
            'sort_order' => $region,
            'definition_type' => $definition,
            'distance' => $distance > 0 ? $distance : null,
            'distance_unit' => '',
            'tax_class_id' => zem_i($row['tax_class'] ?? 0),
            'rates_include_tax' => zem_truthy($row['rates_include_tax'] ?? 0) ? 1 : 0,
            'limit_inclusivity' => zem_i($row['rate_limits_inc'] ?? 0) === 1
                ? 'inclusive' : (zem_i($row['rate_limits_inc'] ?? 0) === 2
                    ? 'exclusive' : ''),
            'price_includes_tax' => zem_truthy($row['total_up_price_inc_tax'] ?? 0) ? 1 : 0,
            'max_package_weight' => zem_f($row['max_weight_per_package'] ?? 0) > 0
                ? zem_f($row['max_weight_per_package']) : null,
            'packaging_weights' => zem_s($row['packaging_weights'] ?? ''),
            'surcharge' => zem_s($row['surcharge'] ?? ''),
            'surcharge_title' => $surchargeTitles[$tkey] ?? '',
        ];
    }

    // Carrier calculator configs (credentials never copied).
    $serviceFlags = [
        'ups' => [
            'shipping_service_gnd' => 'ups_ground',
            'shipping_service_3ds' => 'ups_3_day_select',
            'shipping_service_2da' => 'ups_2nd_day_air',
            'shipping_service_2dm' => 'ups_2nd_day_air_am',
            'shipping_service_1da' => 'ups_next_day_air',
            'shipping_service_1dp' => 'ups_next_day_air_saver',
            'shipping_service_1dm' => 'ups_next_day_air_early',
            'shipping_service_std' => 'ups_standard',
            'shipping_service_xpr' => 'ups_worldwide_express',
            'shipping_service_xdm' => 'ups_worldwide_express_plus',
            'shipping_service_xpd' => 'ups_worldwide_expedited',
            'shipping_service_wxs' => 'ups_worldwide_saver',
        ],
        'fedex' => [
            'shipping_service_fedex_ground' => 'fedex_ground',
            'shipping_service_ground_home_delivery' => 'fedex_home_delivery',
            'shipping_service_fedex_ground_economy' => 'fedex_ground_economy',
            'shipping_service_fedex_2_day' => 'fedex_2_day',
            'shipping_service_fedex_express_saver' => 'fedex_express_saver',
            'shipping_service_standard_overnight' => 'fedex_standard_overnight',
            'shipping_service_priority_overnight' => 'fedex_priority_overnight',
            'shipping_service_fedex_freight_priority' => 'fedex_freight_priority',
            'shipping_service_fedex_freight_economy' => 'fedex_freight_economy',
            'shipping_service_international_ground' => 'fedex_international_ground',
            'shipping_service_international_economy' => 'fedex_international_economy',
            'shipping_service_international_priority_express' => 'fedex_international_priority',
        ],
        'usps' => [
            'domestic_ground_advantage' => 'usps_ground_advantage',
            'domestic_priority' => 'usps_priority_mail',
            'domestic_express' => 'usps_priority_mail_express',
            'domestic_first_class' => 'usps_first_class_mail',
            'domestic_media' => 'usps_media_mail',
            'domestic_library' => 'usps_library_mail',
            'international_pmi' => 'usps_priority_mail_international',
            'international_emi' => 'usps_priority_mail_express_international',
            'international_fcmi_p' => 'usps_first_class_package_international',
        ],
        'freight' => [],
    ];
    $carrierTables = [
        'ups' => 'advshipper_region_ups_configs',
        'fedex' => 'advshipper_region_fedex_configs',
        'usps' => 'advshipper_region_usps_configs',
        'freight' => 'advshipper_region_freightquote_configs',
    ];
    foreach ($carrierTables as $carrier => $table) {
        foreach (($tables[$table] ?? []) as $row) {
            $cid = zem_i($row['config_id'] ?? 0);
            $ref = zem_i($row['method'] ?? 0);
            $key = $keyOf($cid, $ref);
            if (!isset($methods[$key])) {
                continue;
            }
            $services = [];
            foreach ($serviceFlags[$carrier] as $col => $code) {
                if (zem_truthy($row[$col] ?? 0)) {
                    $services[] = $code;
                }
            }
            $config = [];
            $sourceCountryRaw = zem_s($row['source_country'] ?? '');
            if (preg_match('/^[A-Za-z]{2}$/', $sourceCountryRaw)) {
                $config['source_country'] = strtoupper($sourceCountryRaw);
            } elseif (isset($countryIso[zem_i($sourceCountryRaw)])) {
                $config['source_country'] = strtoupper(
                    (string)$countryIso[zem_i($sourceCountryRaw)]);
            }
            // Declared value (legacy "insurance value" is passed to
            // the carrier as declared value; Elite charges no
            // separate insurance premium).
            $declared = 0.0;
            foreach (['ups_insurance_value', 'shipping_insurance_value'] as $col) {
                if (zem_f($row[$col] ?? 0) > 0) {
                    $declared = zem_f($row[$col]);
                }
            }
            $insuranceOn = zem_truthy($row['ups_insurance_enabled'] ?? 0)
                || zem_truthy($row['shipping_insurance'] ?? 0);
            if ($insuranceOn && $declared > 0) {
                $config['declared_value'] = $declared;
            }
            if (zem_s($row['signature'] ?? '') !== '') {
                $config['signature'] = strtolower(zem_s($row['signature']));
            }
            if (zem_truthy($row['shipping_saturday'] ?? 0)) {
                $config['saturday'] = 1;
            }
            if (zem_s($row['packaging_type'] ?? '') !== '') {
                $config['packaging_type'] = zem_s($row['packaging_type']);
            } elseif (zem_s($row['packaging'] ?? '') !== '') {
                $config['packaging_type'] = zem_s($row['packaging']);
            }
            if (zem_s($row['drop_off_type'] ?? '') !== '') {
                $config['pickup_type'] = zem_s($row['drop_off_type']);
            } elseif (zem_s($row['pickup_method'] ?? '') !== '') {
                $config['pickup_type'] = zem_s($row['pickup_method']);
            }
            if (array_key_exists('source_residential', $row)) {
                $config['residential'] = zem_truthy($row['source_residential'])
                    ? 'yes' : 'no';
            }
            if ($carrier === 'freight') {
                if (zem_truthy($row['special_requirement_liftgate'] ?? 0)) {
                    $config['liftgate'] = 1;
                }
                if (zem_truthy($row['special_requirement_inside_pickup'] ?? 0)) {
                    $config['origin_liftgate'] = 1;
                }
                $location = zem_s($row['freightquote_delivery_location'] ?? '');
                $locationMap = [
                    'residential' => 'Residence',
                    'residence' => 'Residence',
                    'commercial' => 'Commercial - No Dock',
                    'commercial_no_dock' => 'Commercial - No Dock',
                    'commercial_with_dock' => 'Commercial - With Dock',
                    'construction' => 'Construction Site',
                    'construction_site' => 'Construction Site',
                    'terminal' => 'Terminal Pickup',
                    'terminal_pickup' => 'Terminal Pickup',
                ];
                $norm = strtolower(str_replace([' ', '-'], '_', $location));
                if (isset($locationMap[$norm])) {
                    $config['delivery_location'] = $locationMap[$norm];
                } elseif ($location !== '') {
                    $warnings[] = 'Legacy freight delivery location "'
                        . $location . '" not recognised; set it in Elite.';
                }
                foreach (['freightquote_price_modifier' => 'price_modifier',
                          'freightquote_handling' => 'handling'] as $src => $dst) {
                    if (zem_s($row[$src] ?? '') !== '') {
                        $config[$dst] = zem_s($row[$src]);
                    }
                }
            }
            $delay = zem_i($row['ups_shipping_delay_days']
                ?? $row['shipping_days_delay']
                ?? $row['freightquote_shipping_days_delay'] ?? 0);
            $methods[$key]['carriers'][] = [
                'carrier' => $carrier,
                'region_key' => zem_i($row['region'] ?? 0),
                'region_is_row_id' => false,
                'services' => implode(',', $services),
                'processing_days' => $delay,
                'source_city' => zem_s($row['source_city'] ?? ''),
                'source_state' => strtoupper(zem_s($row['source_state'] ?? '')),
                'source_postcode' => zem_s($row['source_postcode'] ?? ''),
                'config' => $config,
            ];
            // Region source country from its calculator.
            if (!empty($config['source_country'])) {
                foreach ($methods[$key]['regions'] as &$region) {
                    if (zem_i($region['region'] ?? 0) === zem_i($row['region'] ?? 0)
                        && zem_s($region['source_country'] ?? '') === '') {
                        $region['source_country'] = $config['source_country'];
                    }
                }
                unset($region);
            }
        }
    }
    zem_finish_methods($methods);
    return [
        'source' => 'advanced',
        'custom_field_name' => $customField,
        'warnings' => $warnings,
        'methods' => array_values($methods),
        'boxes' => zem_boxes($tables['advshipper_boxes_manager'] ?? []),
        'postcode_geo' => [],
    ];
}

/* ------------------------------------------------------------------ */
/* Planner: bundle + target snapshot -> operations + report            */
/*                                                                     */
/* Target snapshot shape: methods[], regions[], selections[],         */
/* carriers[], boxes[], postcode_geo[], ledger[] (rows with source,    */
/* fingerprint, mapping_json), custom_field_name.                      */
/* Operations are symbolic; executors resolve region row ids.          */
/* ------------------------------------------------------------------ */

function zem_method_signature(array $fields, array $regions): string
{
    $parts = [zem_s($fields['admin_title'] ?? ''),
        zem_s($fields['method_title'] ?? '')];
    $sigs = [];
    foreach ($regions as $r) {
        $sigs[] = zem_i($r['region'] ?? 0) . '|' . zem_s($r['region_title'] ?? '')
            . '|' . zem_s($r['countries_postcodes'] ?? '')
            . '|' . zem_s($r['table_of_rates'] ?? '');
    }
    sort($sigs);
    return hash('sha256', implode("\n", array_merge($parts, $sigs)));
}

function zem_plan(array $bundle, array $target, array $opts = []): array
{
    $report = [
        'source' => $bundle['source'],
        'fingerprint' => zem_fingerprint($bundle),
        'methods' => ['insert' => 0, 'update' => 0, 'skip' => 0],
        'regions' => ['insert' => 0, 'update' => 0, 'skip' => 0],
        'selections' => ['insert' => 0, 'skip' => 0],
        'carriers' => ['insert' => 0, 'update' => 0, 'skip' => 0],
        'boxes' => ['insert' => 0, 'update' => 0, 'skip' => 0],
        'postcode_geo' => ['insert' => 0, 'skip' => 0],
        'warnings' => $bundle['warnings'] ?? [],
        'mapping' => [],
        'already_applied' => false,
    ];
    $ops = [];

    // Ledger: exact same source content already applied?
    $ledgerMapping = [];
    foreach (($target['ledger'] ?? []) as $row) {
        if (($row['source'] ?? '') === $bundle['source']) {
            $decoded = json_decode((string)($row['mapping_json'] ?? ''), true);
            if (is_array($decoded)) {
                $ledgerMapping = array_merge($ledgerMapping, $decoded);
            }
            if (($row['fingerprint'] ?? '') === $report['fingerprint']) {
                $report['already_applied'] = true;
            }
        }
    }

    $targetMethods = [];
    $maxRef = 0;
    foreach (($target['methods'] ?? []) as $row) {
        $ref = zem_i($row['method_ref'] ?? 0);
        $targetMethods[$ref] = $row;
        $maxRef = max($maxRef, $ref);
    }
    $targetRegionsByMethod = [];
    foreach (($target['regions'] ?? []) as $row) {
        $targetRegionsByMethod[zem_i($row['method_ref'] ?? 0)][] = $row;
    }
    $targetSelections = [];
    foreach (($target['selections'] ?? []) as $row) {
        $targetSelections[zem_i($row['method_ref'] ?? 0)][json_encode([
            zem_s($row['selection_type'] ?? ''), zem_i($row['selection_id'] ?? 0),
            zem_s($row['selection_value'] ?? ''),
            zem_s($row['attributes_json'] ?? ''),
        ])] = true;
    }
    $targetCarriers = [];
    foreach (($target['carriers'] ?? []) as $row) {
        $targetCarriers[zem_i($row['method_ref'] ?? 0) . '|'
            . strtolower(zem_s($row['carrier'] ?? '')) . '|'
            . zem_i($row['region_ref'] ?? 0)] = $row;
    }

    $usedRefs = array_fill_keys(array_keys($targetMethods), true);
    foreach ($bundle['methods'] as $method) {
        $identity = $method['identity'];
        $mappedRef = zem_i($ledgerMapping[$identity] ?? 0);
        $existing = null;
        if ($mappedRef > 0 && isset($targetMethods[$mappedRef])) {
            $existing = $targetMethods[$mappedRef];
        } else {
            // Natural match: same titles + region signature.
            $sig = zem_method_signature($method['fields'], $method['regions']);
            foreach ($targetMethods as $ref => $row) {
                if (zem_method_signature($row,
                        $targetRegionsByMethod[$ref] ?? []) === $sig) {
                    $existing = $row;
                    $mappedRef = $ref;
                    break;
                }
            }
        }
        if ($existing !== null) {
            $ref = $mappedRef;
            $report['methods']['update']++;
        } else {
            $ref = zem_i($method['source_ref'] ?? 0);
            if ($ref <= 0 || isset($usedRefs[$ref])) {
                $ref = ++$maxRef;
            } else {
                $maxRef = max($maxRef, $ref);
            }
            $report['methods']['insert']++;
        }
        $usedRefs[$ref] = true;
        $report['mapping'][$identity] = $ref;
        $fields = $method['fields'];
        $fields['method_ref'] = $ref;
        if ($existing !== null) {
            // Merge: blank source values never erase Elite data.
            foreach ($fields as $k => $v) {
                if (($v === '' || $v === null)
                    && zem_s($existing[$k] ?? '') !== '') {
                    unset($fields[$k]);
                }
            }
        }
        $ops[] = ['op' => 'upsert_method', 'ref' => $ref, 'fields' => $fields,
            'exists' => $existing !== null];

        // Regions.
        $regionIdByNumber = [];
        $existingRegions = $targetRegionsByMethod[$ref] ?? [];
        foreach ($method['regions'] as $region) {
            $number = zem_i($region['region'] ?? 0);
            $match = null;
            foreach ($existingRegions as $row) {
                if (zem_i($row['region'] ?? 0) === $number) {
                    $match = $row;
                    break;
                }
            }
            if ($match === null) {
                foreach ($existingRegions as $row) {
                    if (zem_s($row['region_title'] ?? '') === zem_s($region['region_title'] ?? '')
                        && zem_s($row['countries_postcodes'] ?? '') === zem_s($region['countries_postcodes'] ?? '')
                        && zem_s($row['table_of_rates'] ?? '') === zem_s($region['table_of_rates'] ?? '')) {
                        $match = $row;
                        break;
                    }
                }
            }
            $fields = $region;
            $fields['method_ref'] = $ref;
            if ($match !== null) {
                foreach ($fields as $k => $v) {
                    if (($v === '' || $v === null)
                        && zem_s($match[$k] ?? '') !== '') {
                        unset($fields[$k]);
                    }
                }
                $report['regions']['update']++;
            } else {
                $report['regions']['insert']++;
            }
            $ops[] = ['op' => 'upsert_region', 'ref' => $ref,
                'number' => $number,
                'id' => $match !== null ? zem_i($match['id'] ?? 0) : 0,
                'fields' => $fields];
            if ($match !== null) {
                $regionIdByNumber[$number] = zem_i($match['id'] ?? 0);
            }
        }

        // Selections.
        if (!empty($opts['replace_selections']) && $existing !== null) {
            $ops[] = ['op' => 'delete_selections', 'ref' => $ref];
            $targetSelections[$ref] = [];
        }
        foreach ($method['selections'] as $sel) {
            if (zem_s($sel['selection_type'] ?? '') === ''
                || (zem_i($sel['selection_id'] ?? 0) <= 0
                    && zem_s($sel['selection_value'] ?? '') === '')) {
                continue;
            }
            $key = json_encode([zem_s($sel['selection_type']),
                zem_i($sel['selection_id']), zem_s($sel['selection_value']),
                zem_s($sel['attributes_json'] ?? '')]);
            if (isset($targetSelections[$ref][$key])) {
                $report['selections']['skip']++;
                continue;
            }
            $targetSelections[$ref][$key] = true;
            $report['selections']['insert']++;
            $ops[] = ['op' => 'insert_selection', 'ref' => $ref,
                'fields' => array_merge($sel, ['method_ref' => $ref])];
        }

        // Carriers.
        foreach ($method['carriers'] as $carrier) {
            if (zem_s($carrier['carrier'] ?? '') === '') {
                continue;
            }
            $regionNumber = zem_i($carrier['region_key'] ?? 0);
            $knownRegionId = $regionIdByNumber[$regionNumber] ?? 0;
            $exists = isset($targetCarriers[$ref . '|' . $carrier['carrier']
                . '|' . $knownRegionId])
                || ($knownRegionId === 0 && $regionNumber !== 0
                    && isset($targetCarriers[$ref . '|' . $carrier['carrier'] . '|0']));
            $report['carriers'][$exists ? 'update' : 'insert']++;
            $ops[] = ['op' => 'upsert_carrier', 'ref' => $ref,
                'carrier' => $carrier['carrier'],
                'region_number' => $regionNumber,
                'fields' => [
                    'method_ref' => $ref,
                    'carrier' => $carrier['carrier'],
                    'services' => $carrier['services'],
                    'processing_days' => $carrier['processing_days'],
                    'source_address' => '',
                    'source_city' => $carrier['source_city'],
                    'source_state' => $carrier['source_state'],
                    'source_postcode' => $carrier['source_postcode'],
                    'config_json' => ($carrier['config'] ?? []) === []
                        ? '' : json_encode($carrier['config'],
                            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ]];
        }
    }

    // Boxes.
    $targetBoxes = $target['boxes'] ?? [];
    foreach ($bundle['boxes'] as $box) {
        $match = null;
        foreach ($targetBoxes as $row) {
            if (zem_s($row['title'] ?? '') === $box['title']
                && abs(zem_f($row['length'] ?? 0) - $box['length']) < 0.001
                && abs(zem_f($row['width'] ?? 0) - $box['width']) < 0.001
                && abs(zem_f($row['height'] ?? 0) - $box['height']) < 0.001
                && abs(zem_f($row['weight'] ?? 0) - $box['weight']) < 0.001
                && zem_s($row['box_type'] ?? '') === $box['box_type']) {
                $match = $row;
                break;
            }
        }
        $report['boxes'][$match !== null ? 'update' : 'insert']++;
        $ops[] = ['op' => 'upsert_box',
            'id' => $match !== null ? zem_i($match['id'] ?? 0) : 0,
            'fields' => $box];
        if ($match === null) {
            $targetBoxes[] = $box;
        }
    }

    // Postcode geolocation: insert missing only.
    $targetGeo = [];
    foreach (($target['postcode_geo'] ?? []) as $row) {
        $targetGeo[strtoupper(zem_s($row['country'] ?? '')) . '|'
            . zem_s($row['postcode_prefix'] ?? '')] = true;
    }
    foreach ($bundle['postcode_geo'] as $geo) {
        $key = $geo['country'] . '|' . $geo['postcode_prefix'];
        if (isset($targetGeo[$key])) {
            $report['postcode_geo']['skip']++;
            continue;
        }
        $targetGeo[$key] = true;
        $report['postcode_geo']['insert']++;
        $ops[] = ['op' => 'insert_geo', 'fields' => $geo];
    }

    // Custom product field name.
    $wantedField = zem_s($bundle['custom_field_name'] ?? '');
    $currentField = zem_s($target['custom_field_name'] ?? '');
    if ($wantedField !== '' && $currentField === '') {
        $ops[] = ['op' => 'set_custom_field', 'value' => $wantedField];
        $report['custom_field'] = 'set to ' . $wantedField;
    } elseif ($wantedField !== '' && strcasecmp($wantedField, $currentField) !== 0) {
        $report['warnings'][] = 'Elite custom product field is "'
            . $currentField . '" but the source used "' . $wantedField
            . '"; setting left unchanged — custom-field selections '
            . 'will not match until the field name agrees.';
        $report['custom_field'] = 'conflict (left as ' . $currentField . ')';
    } else {
        $report['custom_field'] = $currentField !== '' ? $currentField : '(none)';
    }

    $ops[] = ['op' => 'ledger', 'source' => $bundle['source'],
        'fingerprint' => $report['fingerprint'],
        'mapping' => $report['mapping']];
    return ['ops' => $ops, 'report' => $report];
}

/* ------------------------------------------------------------------ */
/* In-memory executor (fixture tests + dry-run simulation)             */
/* ------------------------------------------------------------------ */

function zem_apply_ops_to_state(array $state, array $ops): array
{
    $nextRegionId = 1;
    $nextBoxId = 1;
    $nextSelectionId = 1;
    $nextCarrierId = 1;
    foreach (($state['regions'] ?? []) as $r) {
        $nextRegionId = max($nextRegionId, zem_i($r['id'] ?? 0) + 1);
    }
    foreach (($state['boxes'] ?? []) as $r) {
        $nextBoxId = max($nextBoxId, zem_i($r['id'] ?? 0) + 1);
    }
    foreach (($state['selections'] ?? []) as $r) {
        $nextSelectionId = max($nextSelectionId, zem_i($r['id'] ?? 0) + 1);
    }
    foreach (($state['carriers'] ?? []) as $r) {
        $nextCarrierId = max($nextCarrierId, zem_i($r['id'] ?? 0) + 1);
    }
    $regionIdByRefNumber = [];
    foreach (($state['regions'] ?? []) as $r) {
        $regionIdByRefNumber[zem_i($r['method_ref'] ?? 0) . ':'
            . zem_i($r['region'] ?? 0)] = zem_i($r['id'] ?? 0);
    }
    foreach ($ops as $op) {
        switch ($op['op']) {
            case 'upsert_method':
                $found = false;
                foreach ($state['methods'] as &$row) {
                    if (zem_i($row['method_ref'] ?? 0) === $op['ref']) {
                        $row = array_merge($row, $op['fields']);
                        $found = true;
                    }
                }
                unset($row);
                if (!$found) {
                    $state['methods'][] = $op['fields'];
                }
                break;
            case 'upsert_region':
                $id = zem_i($op['id'] ?? 0);
                if ($id > 0) {
                    foreach ($state['regions'] as &$row) {
                        if (zem_i($row['id'] ?? 0) === $id) {
                            $row = array_merge($row, $op['fields']);
                        }
                    }
                    unset($row);
                } else {
                    $id = $nextRegionId++;
                    $state['regions'][] = array_merge(['id' => $id], $op['fields']);
                }
                $regionIdByRefNumber[$op['ref'] . ':' . $op['number']] = $id;
                break;
            case 'delete_selections':
                $state['selections'] = array_values(array_filter(
                    $state['selections'] ?? [],
                    static fn($r) => zem_i($r['method_ref'] ?? 0) !== $op['ref']));
                break;
            case 'insert_selection':
                $state['selections'][] = array_merge(
                    ['id' => $nextSelectionId++], $op['fields']);
                break;
            case 'upsert_carrier':
                $regionId = $op['region_number'] === 0 ? 0
                    : ($regionIdByRefNumber[$op['ref'] . ':'
                        . $op['region_number']] ?? 0);
                $fields = array_merge($op['fields'],
                    ['region_ref' => $regionId]);
                $found = false;
                foreach ($state['carriers'] as &$row) {
                    if (zem_i($row['method_ref'] ?? 0) === $op['ref']
                        && strtolower(zem_s($row['carrier'] ?? '')) === $op['carrier']
                        && zem_i($row['region_ref'] ?? 0) === $regionId) {
                        $row = array_merge($row, $fields);
                        $found = true;
                    }
                }
                unset($row);
                if (!$found) {
                    $state['carriers'][] = array_merge(
                        ['id' => $nextCarrierId++], $fields);
                }
                break;
            case 'upsert_box':
                $id = zem_i($op['id'] ?? 0);
                if ($id > 0) {
                    foreach ($state['boxes'] as &$row) {
                        if (zem_i($row['id'] ?? 0) === $id) {
                            $row = array_merge($row, $op['fields']);
                        }
                    }
                    unset($row);
                } else {
                    $state['boxes'][] = array_merge(
                        ['id' => $nextBoxId++], $op['fields']);
                }
                break;
            case 'insert_geo':
                $state['postcode_geo'][] = $op['fields'];
                break;
            case 'set_custom_field':
                $state['custom_field_name'] = $op['value'];
                break;
            case 'ledger':
                $exists = false;
                foreach (($state['ledger'] ?? []) as $row) {
                    if (($row['source'] ?? '') === $op['source']
                        && ($row['fingerprint'] ?? '') === $op['fingerprint']) {
                        $exists = true;
                    }
                }
                if (!$exists) {
                    $state['ledger'][] = [
                        'source' => $op['source'],
                        'fingerprint' => $op['fingerprint'],
                        'mapping_json' => json_encode($op['mapping']),
                    ];
                }
                break;
        }
    }
    return $state;
}

/* ------------------------------------------------------------------ */
/* MySQL layer (mysqli; source tables are only SELECTed)               */
/* ------------------------------------------------------------------ */

final class ZemDb
{
    public mysqli $db;
    public string $prefix;
    private array $tableCache = [];
    private array $columnCache = [];

    public function __construct(mysqli $db, string $prefix)
    {
        $this->db = $db;
        $this->prefix = $prefix;
    }

    public function tableExists(string $actual): bool
    {
        if (!isset($this->tableCache[$actual])) {
            $stmt = $this->db->prepare(
                'SELECT COUNT(*) FROM information_schema.TABLES'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
            $stmt->bind_param('s', $actual);
            $stmt->execute();
            $stmt->bind_result($count);
            $stmt->fetch();
            $stmt->close();
            $this->tableCache[$actual] = (int)$count > 0;
        }
        return $this->tableCache[$actual];
    }

    /** Actual table name for a base name, prefixed or not, or null. */
    public function resolve(string $base): ?string
    {
        $prefixed = $this->prefix . $base;
        if ($prefixed !== $base && $this->tableExists($prefixed)) {
            return $prefixed;
        }
        return $this->tableExists($base) ? $base : null;
    }

    /** Target table name: always the prefixed form. */
    public function target(string $base): string
    {
        return $this->resolve($base) ?? ($this->prefix . $base);
    }

    public function columns(string $actual): array
    {
        if (!isset($this->columnCache[$actual])) {
            $cols = [];
            if ($this->tableExists($actual)) {
                $res = $this->db->query('SHOW COLUMNS FROM `'
                    . str_replace('`', '', $actual) . '`');
                while ($row = $res->fetch_assoc()) {
                    $cols[] = $row['Field'];
                }
            }
            $this->columnCache[$actual] = $cols;
        }
        return $this->columnCache[$actual];
    }

    public function rows(string $actual): array
    {
        if (!$this->tableExists($actual)) {
            return [];
        }
        $res = $this->db->query('SELECT * FROM `'
            . str_replace('`', '', $actual) . '`');
        $rows = [];
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        return $rows;
    }

    public function rowsByBase(string $base): array
    {
        $actual = $this->resolve($base);
        return $actual === null ? [] : $this->rows($actual);
    }

    public function hasBase(string $base): bool
    {
        return $this->resolve($base) !== null;
    }

    /** Insert/update $fields in $actual, only columns that exist. */
    public function upsert(string $actual, array $fields,
        ?string $whereColumn, $whereValue): int
    {
        $cols = array_values(array_intersect(array_keys($fields),
            $this->columns($actual)));
        if ($cols === []) {
            return 0;
        }
        $types = '';
        $values = [];
        foreach ($cols as $col) {
            $v = $fields[$col];
            if (is_int($v)) {
                $types .= 'i';
            } elseif (is_float($v)) {
                $types .= 'd';
            } else {
                $types .= 's';
                $v = $v === null ? null : (string)$v;
            }
            $values[] = $v;
        }
        if ($whereColumn !== null) {
            $set = implode(', ', array_map(
                static fn($c) => '`' . $c . '` = ?', $cols));
            $sql = 'UPDATE `' . $actual . '` SET ' . $set
                . ' WHERE `' . $whereColumn . '` = ?';
            $types .= is_int($whereValue) ? 'i' : 's';
            $values[] = $whereValue;
            $stmt = $this->db->prepare($sql);
            $stmt->bind_param($types, ...$values);
            $stmt->execute();
            $affected = $stmt->affected_rows;
            $stmt->close();
            if ($affected > 0) {
                return (int)$whereValue;
            }
            // Row may exist with identical values (affected 0);
            // check before inserting a duplicate.
            $check = $this->db->prepare('SELECT COUNT(*) FROM `'
                . $actual . '` WHERE `' . $whereColumn . '` = ?');
            $t = is_int($whereValue) ? 'i' : 's';
            $check->bind_param($t, $whereValue);
            $check->execute();
            $check->bind_result($count);
            $check->fetch();
            $check->close();
            if ((int)$count > 0) {
                return (int)$whereValue;
            }
        }
        $sql = 'INSERT INTO `' . $actual . '` ('
            . implode(', ', array_map(static fn($c) => '`' . $c . '`', $cols))
            . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?'))
            . ')';
        $stmt = $this->db->prepare($sql);
        // $types/$values may carry the UPDATE WHERE parameter;
        // the INSERT binds only the column values.
        $insertTypes = substr($types, 0, count($cols));
        $insertValues = array_slice($values, 0, count($cols));
        $stmt->bind_param($insertTypes, ...$insertValues);
        $stmt->execute();
        $id = (int)$this->db->insert_id;
        $stmt->close();
        return $id;
    }

    public function ensureTargetSchema(): void
    {
        $p = $this->prefix . 'zenx_elite_shipping_';
        $ddl = [
            "CREATE TABLE IF NOT EXISTS {$p}methods (
                method_ref int NOT NULL, admin_title varchar(191) NOT NULL DEFAULT '',
                method_title text, enabled tinyint NOT NULL DEFAULT 1,
                sort_order int NOT NULL DEFAULT 0, fallover tinyint NOT NULL DEFAULT 0,
                availability_mode varchar(32) NOT NULL DEFAULT '',
                availability_start datetime NULL, availability_end datetime NULL,
                weekly_start_day tinyint NULL, weekly_start_time varchar(8) NOT NULL DEFAULT '',
                weekly_cutoff_day tinyint NULL, weekly_cutoff_time varchar(8) NOT NULL DEFAULT '',
                usage_limit int NOT NULL DEFAULT 0,
                shipping_mode varchar(32) NOT NULL DEFAULT '',
                shipping_datetime datetime NULL, weekly_shipping_day tinyint NULL,
                weekly_shipping_time varchar(8) NOT NULL DEFAULT '',
                weeks_to_show int NOT NULL DEFAULT 1,
                source_city varchar(100) NOT NULL DEFAULT '',
                source_state varchar(10) NOT NULL DEFAULT '',
                source_postcode varchar(20) NOT NULL DEFAULT '',
                processing_days int NOT NULL DEFAULT 0,
                show_package_size tinyint NOT NULL DEFAULT 1,
                show_processing_days tinyint NOT NULL DEFAULT 1,
                PRIMARY KEY (method_ref)) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS {$p}regions (
                id int NOT NULL AUTO_INCREMENT, method_ref int NOT NULL,
                region int NOT NULL DEFAULT 1, region_title varchar(191) NOT NULL DEFAULT '',
                countries_postcodes text, table_of_rates text,
                sort_order int NOT NULL DEFAULT 0,
                admin_title varchar(191) NOT NULL DEFAULT '',
                definition_type varchar(20) NOT NULL DEFAULT 'address',
                distance decimal(10,2) NULL, distance_unit varchar(10) NOT NULL DEFAULT 'mi',
                tax_class_id int NOT NULL DEFAULT 0,
                rates_include_tax tinyint NOT NULL DEFAULT 0,
                limit_inclusivity varchar(20) NOT NULL DEFAULT '',
                price_includes_tax tinyint NOT NULL DEFAULT 0,
                max_package_weight decimal(10,2) NULL,
                packaging_weights text, surcharge text,
                surcharge_title varchar(191) NOT NULL DEFAULT '',
                source_country varchar(10) NOT NULL DEFAULT '',
                source_city varchar(100) NOT NULL DEFAULT '',
                source_state varchar(10) NOT NULL DEFAULT '',
                source_postcode varchar(20) NOT NULL DEFAULT '',
                PRIMARY KEY (id), KEY idx_method (method_ref)) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS {$p}carrier_configs (
                id int NOT NULL AUTO_INCREMENT, method_ref int NOT NULL,
                region_ref int NOT NULL DEFAULT 0, carrier varchar(20) NOT NULL,
                services varchar(255) NOT NULL DEFAULT '',
                processing_days int NOT NULL DEFAULT 0,
                source_address varchar(191) NOT NULL DEFAULT '',
                source_city varchar(100) NOT NULL DEFAULT '',
                source_state varchar(10) NOT NULL DEFAULT '',
                source_postcode varchar(20) NOT NULL DEFAULT '',
                config_json text,
                PRIMARY KEY (id),
                UNIQUE KEY idx_method_carrier_region (method_ref, carrier, region_ref)
                ) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS {$p}method_selections (
                id int NOT NULL AUTO_INCREMENT, method_ref int NOT NULL,
                selection_type varchar(20) NOT NULL,
                selection_id int NOT NULL DEFAULT 0,
                selection_value varchar(191) NOT NULL DEFAULT '',
                attributes_json text,
                PRIMARY KEY (id), KEY idx_method (method_ref)) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS {$p}boxes (
                id int NOT NULL AUTO_INCREMENT, title varchar(100) NOT NULL DEFAULT '',
                length decimal(8,2) NOT NULL DEFAULT 0, width decimal(8,2) NOT NULL DEFAULT 0,
                height decimal(8,2) NOT NULL DEFAULT 0, weight decimal(8,2) NOT NULL DEFAULT 0,
                volume decimal(12,2) NOT NULL DEFAULT 0,
                box_type varchar(40) NOT NULL DEFAULT 'custom_box',
                status tinyint NOT NULL DEFAULT 1,
                PRIMARY KEY (id)) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS {$p}postcode_geo (
                id int NOT NULL AUTO_INCREMENT, country varchar(10) NOT NULL DEFAULT '',
                postcode_prefix varchar(20) NOT NULL DEFAULT '',
                latitude decimal(10,6) NOT NULL DEFAULT 0,
                longitude decimal(10,6) NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                UNIQUE KEY idx_country_prefix (country, postcode_prefix)
                ) DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS {$p}migrations (
                id int NOT NULL AUTO_INCREMENT, source varchar(20) NOT NULL,
                fingerprint char(64) NOT NULL, mapping_json text,
                applied_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY idx_source_fingerprint (source, fingerprint)
                ) DEFAULT CHARSET=utf8mb4",
        ];
        foreach ($ddl as $sql) {
            $this->db->query($sql);
        }
        $this->tableCache = [];
        $this->columnCache = [];
    }
}

function zem_sql_literal($v): string
{
    if ($v === null) {
        return 'NULL';
    }
    if (is_int($v) || is_float($v)) {
        return (string)$v;
    }
    return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], (string)$v) . "'";
}

/** SQL backup of Elite target tables + custom-field setting. */
function zem_backup_sql(ZemDb $db): string
{
    $out = "-- zenX Elite Shipper migration backup " . date('c') . "\n"
        . "-- INSERT-only snapshot of Elite target tables taken before\n"
        . "-- migration. To restore: back up again first, then clear\n"
        . "-- the Elite tables below and load this file.\n"
        . "SET FOREIGN_KEY_CHECKS=0;\n";
    foreach (['methods', 'regions', 'method_selections',
              'carrier_configs', 'boxes', 'postcode_geo',
              'migrations'] as $suffix) {
        $actual = $db->resolve('zenx_elite_shipping_' . $suffix);
        if ($actual === null) {
            $out .= "-- table zenx_elite_shipping_{$suffix} did not exist\n";
            continue;
        }
        $rows = $db->rows($actual);
        $out .= "-- {$actual}: " . count($rows) . " row(s)\n";
        foreach ($rows as $row) {
            // Never write credential-looking values to the backup.
            foreach (array_keys($row) as $col) {
                if (preg_match('/(secret|password|token|api_?key|'
                    . 'client_?id|credential)/i', $col)) {
                    $row[$col] = '';
                }
            }
            if (!empty($row['config_json'])) {
                $decoded = json_decode((string)$row['config_json'], true);
                if (is_array($decoded)) {
                    $stripped = 0;
                    $row['config_json'] = json_encode(
                        zem_strip_secrets($decoded, $stripped));
                }
            }
            $cols = array_keys($row);
            $out .= 'INSERT INTO `' . $actual . '` ('
                . implode(', ', array_map(static fn($c) => '`' . $c . '`', $cols))
                . ') VALUES ('
                . implode(', ', array_map('zem_sql_literal', array_values($row)))
                . ");\n";
        }
    }
    $config = $db->resolve('configuration');
    if ($config !== null) {
        $stmt = $db->db->prepare('SELECT configuration_value FROM `'
            . $config . '` WHERE configuration_key = ? LIMIT 1');
        $key = 'MODULE_SHIPPING_ZENXELITESHIPPER_CUSTOM_FIELD_NAME';
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $stmt->bind_result($value);
        if ($stmt->fetch()) {
            $out .= "-- Elite custom field name was: "
                . zem_sql_literal($value) . "\n";
        }
        $stmt->close();
    }
    return $out . "SET FOREIGN_KEY_CHECKS=1;\n";
}

function zem_load_target(ZemDb $db): array
{
    $customField = '';
    $config = $db->resolve('configuration');
    if ($config !== null) {
        $stmt = $db->db->prepare('SELECT configuration_value FROM `'
            . $config . '` WHERE configuration_key = ? LIMIT 1');
        $key = 'MODULE_SHIPPING_ZENXELITESHIPPER_CUSTOM_FIELD_NAME';
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $stmt->bind_result($value);
        if ($stmt->fetch()) {
            $customField = (string)$value;
        }
        $stmt->close();
    }
    return [
        'methods' => $db->rowsByBase('zenx_elite_shipping_methods'),
        'regions' => $db->rowsByBase('zenx_elite_shipping_regions'),
        'selections' => $db->rowsByBase('zenx_elite_shipping_method_selections'),
        'carriers' => $db->rowsByBase('zenx_elite_shipping_carrier_configs'),
        'boxes' => $db->rowsByBase('zenx_elite_shipping_boxes'),
        'postcode_geo' => $db->rowsByBase('zenx_elite_shipping_postcode_geo'),
        'ledger' => $db->rowsByBase('zenx_elite_shipping_migrations'),
        'custom_field_name' => $customField,
    ];
}

function zem_load_bundle(ZemDb $db, string $source, array $opts): ?array
{
    if ($source === 'zenx') {
        if (!$db->hasBase('zenx_shipping_methods')) {
            return null;
        }
        $tables = [];
        foreach (['methods', 'regions', 'tag_methods', 'carrier_configs',
                  'origins', 'processing', 'boxes', 'method_selections',
                  'postcode_geo'] as $suffix) {
            $tables[$suffix] = $db->rowsByBase('zenx_shipping_' . $suffix);
        }
        $products = $db->resolve('products');
        $opts['products_has_shipping_column'] = $products !== null
            && in_array('Shipping', $db->columns($products), true);
        return zem_bundle_from_zenx($tables, $opts);
    }
    if (!$db->hasBase('advshipper_method_configs')) {
        return null;
    }
    $tables = [];
    foreach (['advshipper_configs', 'advshipper_method_configs',
              'advshipper_method_admin_titles', 'advshipper_method_titles',
              'advshipper_method_categories', 'advshipper_method_manufacturers',
              'advshipper_method_products',
              'advshipper_method_custom_product_field_values',
              'advshipper_region_configs', 'advshipper_region_titles',
              'advshipper_region_admin_titles',
              'advshipper_region_surcharge_titles',
              'advshipper_region_ups_configs',
              'advshipper_region_fedex_configs',
              'advshipper_region_usps_configs',
              'advshipper_region_freightquote_configs',
              'advshipper_boxes_manager'] as $base) {
        $tables[$base] = $db->rowsByBase($base);
    }
    $opts['country_iso'] = [];
    foreach ($db->rowsByBase('countries') as $row) {
        $opts['country_iso'][zem_i($row['countries_id'] ?? 0)] =
            zem_s($row['countries_iso_code_2'] ?? '');
    }
    $opts['product_attribute'] = [];
    foreach ($db->rowsByBase('products_attributes') as $row) {
        $opts['product_attribute'][zem_i($row['products_attributes_id'] ?? 0)] = [
            zem_i($row['options_id'] ?? 0),
            zem_i($row['options_values_id'] ?? 0),
        ];
    }
    return zem_bundle_from_advanced($tables, $opts);
}

function zem_execute_ops(ZemDb $db, array $ops): void
{
    $t = static fn($suffix) => $db->target('zenx_elite_shipping_' . $suffix);
    $regionIdByRefNumber = [];
    foreach ($db->rowsByBase('zenx_elite_shipping_regions') as $row) {
        $regionIdByRefNumber[zem_i($row['method_ref'] ?? 0) . ':'
            . zem_i($row['region'] ?? 0)] = zem_i($row['id'] ?? 0);
    }
    foreach ($ops as $op) {
      try {
        switch ($op['op']) {
            case 'upsert_method':
                $db->upsert($t('methods'), $op['fields'],
                    'method_ref', $op['ref']);
                break;
            case 'upsert_region':
                $id = $db->upsert($t('regions'), $op['fields'],
                    zem_i($op['id'] ?? 0) > 0 ? 'id' : null,
                    zem_i($op['id'] ?? 0));
                if ($id <= 0) {
                    // Insert into an auto-increment table returns id;
                    // fall back to lookup by method + region number.
                    foreach ($db->rows($t('regions')) as $row) {
                        if (zem_i($row['method_ref'] ?? 0) === $op['ref']
                            && zem_i($row['region'] ?? 0) === $op['number']) {
                            $id = zem_i($row['id'] ?? 0);
                        }
                    }
                }
                $regionIdByRefNumber[$op['ref'] . ':' . $op['number']] = $id;
                break;
            case 'delete_selections':
                $stmt = $db->db->prepare('DELETE FROM `'
                    . $t('method_selections') . '` WHERE method_ref = ?');
                $ref = $op['ref'];
                $stmt->bind_param('i', $ref);
                $stmt->execute();
                $stmt->close();
                break;
            case 'insert_selection':
                $db->upsert($t('method_selections'), $op['fields'], null, null);
                break;
            case 'upsert_carrier':
                $regionId = $op['region_number'] === 0 ? 0
                    : ($regionIdByRefNumber[$op['ref'] . ':'
                        . $op['region_number']] ?? 0);
                $fields = array_merge($op['fields'],
                    ['region_ref' => $regionId]);
                // Find existing row id for a true upsert.
                $existingId = 0;
                foreach ($db->rows($t('carrier_configs')) as $row) {
                    if (zem_i($row['method_ref'] ?? 0) === $op['ref']
                        && strtolower(zem_s($row['carrier'] ?? '')) === $op['carrier']
                        && zem_i($row['region_ref'] ?? 0) === $regionId) {
                        $existingId = zem_i($row['id'] ?? 0);
                        break;
                    }
                }
                $db->upsert($t('carrier_configs'), $fields,
                    $existingId > 0 ? 'id' : null, $existingId);
                break;
            case 'upsert_box':
                $db->upsert($t('boxes'), $op['fields'],
                    zem_i($op['id'] ?? 0) > 0 ? 'id' : null,
                    zem_i($op['id'] ?? 0));
                break;
            case 'insert_geo':
                $db->upsert($t('postcode_geo'), $op['fields'], null, null);
                break;
            case 'set_custom_field':
                $config = $db->target('configuration');
                $key = 'MODULE_SHIPPING_ZENXELITESHIPPER_CUSTOM_FIELD_NAME';
                $stmt = $db->db->prepare('SELECT configuration_id FROM `'
                    . $config . '` WHERE configuration_key = ? LIMIT 1');
                $stmt->bind_param('s', $key);
                $stmt->execute();
                $stmt->bind_result($cid);
                $found = $stmt->fetch();
                $stmt->close();
                if ($found) {
                    $stmt = $db->db->prepare('UPDATE `' . $config
                        . '` SET configuration_value = ?'
                        . ' WHERE configuration_key = ?');
                    $value = $op['value'];
                    $stmt->bind_param('ss', $value, $key);
                    $stmt->execute();
                    $stmt->close();
                } else {
                    $title = 'Custom Product Field Name';
                    $desc = 'Products-table column whose value assigns '
                        . 'products to methods.';
                    $stmt = $db->db->prepare('INSERT INTO `' . $config
                        . '` (configuration_title, configuration_key,'
                        . ' configuration_value, configuration_description,'
                        . ' configuration_group_id, sort_order, use_function,'
                        . ' set_function, date_added)'
                        . ' VALUES (?, ?, ?, ?, 6, 950, \'\', \'\', now())');
                    $value = $op['value'];
                    $stmt->bind_param('ssss', $title, $key, $value, $desc);
                    $stmt->execute();
                    $stmt->close();
                }
                break;
            case 'ledger':
                $stmt = $db->db->prepare('INSERT IGNORE INTO `'
                    . $t('migrations')
                    . '` (source, fingerprint, mapping_json)'
                    . ' VALUES (?, ?, ?)');
                $mappingJson = json_encode($op['mapping']);
                $source = $op['source'];
                $fingerprint = $op['fingerprint'];
                $stmt->bind_param('sss', $source,
                    $fingerprint, $mappingJson);
                $stmt->execute();
                $stmt->close();
                break;
        }
      } catch (Throwable $e) {
        throw new RuntimeException($op['op'] . ': ' . $e->getMessage(), 0, $e);
      }
    }
}

/* ------------------------------------------------------------------ */
/* CLI                                                                 */
/* ------------------------------------------------------------------ */

function zem_usage(): string
{
    return "zenX Elite Shipper migration script v" . ZEM_VERSION . "\n"
        . "Usage: php zenx-elite-migration.php [options]\n"
        . "  --source=auto|zenx|advanced|both  (default auto: zenX if\n"
        . "                                     present, else legacy)\n"
        . "  --apply                           write (default dry-run)\n"
        . "  --backup-dir=PATH                 required with --apply;\n"
        . "                                     use a folder outside webroot\n"
        . "  --store-root=PATH                 Zen Cart root\n"
        . "  --language-id=N                   legacy title language (1)\n"
        . "  --replace-selections              replace migrated selections\n"
        . "  --json                            JSON report\n"
        . "  --help\n";
}

function zem_main(array $argv): int
{
    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
        echo "CLI only. Run this script from a shell, then delete it.\n";
        return 1;
    }
    $opts = ['source' => 'auto', 'apply' => false, 'backup-dir' => '',
        'store-root' => '', 'language-id' => 1,
        'replace-selections' => false, 'json' => false];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            echo zem_usage();
            return 0;
        }
        if ($arg === '--apply') {
            $opts['apply'] = true;
        } elseif ($arg === '--replace-selections') {
            $opts['replace-selections'] = true;
        } elseif ($arg === '--json') {
            $opts['json'] = true;
        } elseif (preg_match('/^--([a-z-]+)=(.*)$/', $arg, $m)
            && array_key_exists($m[1], $opts)) {
            $opts[$m[1]] = $m[2];
        } else {
            fwrite(STDERR, "Unknown option: {$arg}\n" . zem_usage());
            return 1;
        }
    }
    if (!in_array($opts['source'], ['auto', 'zenx', 'advanced', 'both'], true)) {
        fwrite(STDERR, "Invalid --source\n" . zem_usage());
        return 1;
    }
    if ($opts['apply'] && zem_s($opts['backup-dir']) === '') {
        fwrite(STDERR, "--apply requires --backup-dir=PATH "
            . "(outside the webroot).\n");
        return 1;
    }

    // Locate the store configure.php.
    $roots = array_filter([$opts['store-root'], getcwd(), __DIR__,
        dirname(__DIR__)]);
    $configure = null;
    foreach ($roots as $root) {
        if (is_file($root . '/includes/configure.php')) {
            $configure = $root . '/includes/configure.php';
            break;
        }
    }
    if ($configure === null) {
        fwrite(STDERR, "includes/configure.php not found; "
            . "use --store-root=PATH.\n");
        return 1;
    }
    require $configure;
    foreach (['DB_SERVER', 'DB_SERVER_USERNAME', 'DB_SERVER_PASSWORD',
              'DB_DATABASE'] as $const) {
        if (!defined($const)) {
            fwrite(STDERR, "configure.php is missing {$const}.\n");
            return 1;
        }
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $mysqli = new mysqli(DB_SERVER, DB_SERVER_USERNAME,
        DB_SERVER_PASSWORD, DB_DATABASE);
    $mysqli->set_charset('utf8mb4');
    $db = new ZemDb($mysqli, defined('DB_PREFIX') ? DB_PREFIX : '');

    $sources = [];
    if ($opts['source'] === 'auto') {
        $sources = [$db->hasBase('zenx_shipping_methods') ? 'zenx' : 'advanced'];
    } elseif ($opts['source'] === 'both') {
        $sources = ['zenx', 'advanced'];
    } else {
        $sources = [$opts['source']];
    }

    $reports = [];
    $backupFile = null;
    foreach ($sources as $source) {
        $bundle = zem_load_bundle($db, $source,
            ['language_id' => zem_i($opts['language-id'])]);
        if ($bundle === null || $bundle['methods'] === []) {
            $reports[] = ['source' => $source, 'found' => false];
            continue;
        }
        $target = zem_load_target($db);
        $plan = zem_plan($bundle, $target, [
            'replace_selections' => $opts['replace-selections'],
        ]);
        $report = $plan['report'];
        $report['found'] = true;
        $report['dry_run'] = !$opts['apply'];
        if ($opts['apply']) {
            if ($backupFile === null) {
                $dir = rtrim((string)$opts['backup-dir'], '/');
                if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
                    fwrite(STDERR, "Cannot create backup dir {$dir}\n");
                    return 1;
                }
                $backupFile = $dir . '/zenx-elite-backup-'
                    . date('Ymd-His') . '-' . getmypid() . '.sql';
                if (file_put_contents($backupFile, zem_backup_sql($db)) === false) {
                    fwrite(STDERR, "Cannot write backup {$backupFile}; "
                        . "nothing was changed.\n");
                    return 1;
                }
                chmod($backupFile, 0600);
            }
            $db->ensureTargetSchema();
            // Re-plan against the ensured schema snapshot.
            $plan = zem_plan($bundle, zem_load_target($db), [
                'replace_selections' => $opts['replace-selections'],
            ]);
            $report = array_merge($report, $plan['report']);
            $report['found'] = true;
            $report['dry_run'] = false;
            $mysqli->begin_transaction();
            try {
                zem_execute_ops($db, $plan['ops']);
                $mysqli->commit();
            } catch (Throwable $e) {
                $mysqli->rollback();
                fwrite(STDERR, 'Migration failed and was rolled back '
                    . '(note: MyISAM tables cannot roll back; restore '
                    . 'from ' . $backupFile . ' if needed): '
                    . $e->getMessage() . "\n");
                return 1;
            }
            $report['backup'] = $backupFile;
        }
        $reports[] = $report;
    }

    $foundAny = false;
    foreach ($reports as $r) {
        $foundAny = $foundAny || !empty($r['found']);
    }
    if ($opts['json']) {
        echo json_encode(['version' => ZEM_VERSION,
            'apply' => $opts['apply'], 'backup' => $backupFile,
            'reports' => $reports],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    } else {
        foreach ($reports as $r) {
            if (empty($r['found'])) {
                echo ucfirst($r['source']) . ": no source data found.\n";
                continue;
            }
            echo ucfirst($r['source']) . ' -> zenX Elite Shipper'
                . ($r['dry_run'] ? ' (DRY RUN — nothing written)' : '')
                . ($r['already_applied'] ? ' [already applied]' : '')
                . "\n";
            foreach (['methods', 'regions', 'selections', 'carriers',
                      'boxes', 'postcode_geo'] as $kind) {
                $c = $r[$kind];
                echo '  ' . str_pad($kind, 14)
                    . 'insert ' . ($c['insert'] ?? 0)
                    . ', update ' . ($c['update'] ?? 0)
                    . ', skip ' . ($c['skip'] ?? 0) . "\n";
            }
            echo '  custom field: ' . $r['custom_field'] . "\n";
            foreach ($r['warnings'] as $warning) {
                echo '  WARNING: ' . $warning . "\n";
            }
        }
        if ($backupFile !== null) {
            echo 'Backup written: ' . $backupFile . "\n";
        }
        if ($foundAny && !$opts['apply']) {
            echo "Dry run only. Re-run with --apply "
                . "--backup-dir=/path/outside/webroot to migrate.\n";
        }
    }
    return $foundAny ? 0 : 2;
}

if (PHP_SAPI === 'cli'
    && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(zem_main($argv ?? []));
}
