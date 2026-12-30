<?php
/**
 * Vanilla fixture test: no database, no Zen Cart. Exercises the
 * bundle builders, planner and in-memory executor against an empty
 * Elite target plus one pre-existing Elite method, for both sources,
 * and proves a second run inserts no duplicates.
 *
 * Run: php tests/fixture-test.php   (exit 0 = pass)
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); die('Illegal Access'); }

require dirname(__DIR__) . '/zenx-elite-migration.php';

$failures = [];
$checks = 0;
function check(bool $cond, string $label): void
{
    global $failures, $checks;
    $checks++;
    if (!$cond) {
        $failures[] = $label;
        echo "FAIL: {$label}\n";
    } else {
        echo "ok: {$label}\n";
    }
}

function empty_target(): array
{
    return ['methods' => [], 'regions' => [], 'selections' => [],
        'carriers' => [], 'boxes' => [], 'postcode_geo' => [],
        'ledger' => [], 'custom_field_name' => ''];
}

/* ---------------- zenX Shipping fixture ---------------- */
$zenxTables = [
    'methods' => [
        ['method_ref' => 1, 'admin_title' => 'Stock', 'method_title' => 'Ground',
            'enabled' => 1, 'source_city' => '', 'source_state' => '',
            'source_postcode' => '', 'processing_days' => 0],
        ['method_ref' => 2, 'admin_title' => 'Vendor Freight',
            'method_title' => 'Freight', 'enabled' => 1],
    ],
    'regions' => [
        ['id' => 10, 'method_ref' => 1, 'region' => 1,
            'region_title' => 'US', 'countries_postcodes' => 'US',
            'table_of_rates' => '<weight>0-5:usps,5-150:ups,150-*:freightquote</weight>',
            'limit_inclusivity' => 'exclusive'],
        ['id' => 11, 'method_ref' => 2, 'region' => 1,
            'region_title' => 'US', 'countries_postcodes' => 'US',
            'table_of_rates' => '<weight>150-*:freight</weight>'],
    ],
    'tag_methods' => [
        ['tag' => 'Stock', 'method_ref' => 1],
        ['tag' => 'Vendor_Freight', 'method_ref' => 2],
    ],
    'carrier_configs' => [
        ['method_ref' => 1, 'carrier' => 'ups', 'region_ref' => 10,
            'services' => 'ups_ground', 'processing_days' => 2,
            'source_city' => 'Springfield', 'source_state' => 'IL',
            'source_postcode' => '62701',
            'config_json' => json_encode(['declared_value' => 250,
                'api_key' => 'SECRET-VALUE', 'signature' => 'signature'])],
        ['method_ref' => 2, 'carrier' => 'freightquote', 'region_ref' => 0,
            'services' => '', 'processing_days' => 3,
            'source_city' => 'Shelbyville', 'source_state' => 'IL',
            'source_postcode' => '62565',
            'config_json' => json_encode(['liftgate' => 1,
                'client_secret' => 'SECRET-VALUE'])],
    ],
    'origins' => [
        ['tag' => 'Vendor_Freight', 'name' => 'Vendor', 'address' => '1 Way',
            'city' => 'Shelbyville', 'state' => 'IL', 'postcode' => '62565'],
    ],
    'processing' => [['tag' => 'Stock', 'carrier' => 'ups', 'days' => 2]],
    'boxes' => [
        ['title' => 'Small', 'length' => 8, 'width' => 6, 'height' => 4,
            'weight' => 10, 'volume' => 0, 'box_type' => 'custom_box',
            'status' => 1],
    ],
    'method_selections' => [
        ['method_ref' => 1, 'selection_type' => 'category',
            'selection_id' => 5, 'selection_value' => '',
            'attributes_json' => ''],
    ],
    'postcode_geo' => [
        ['country' => 'US', 'postcode_prefix' => '627',
            'latitude' => 39.78, 'longitude' => -89.65],
    ],
];
$bundle = zem_bundle_from_zenx($zenxTables,
    ['products_has_shipping_column' => true]);
check(count($bundle['methods']) === 2, 'zenx: 2 methods');
check($bundle['custom_field_name'] === 'Shipping', 'zenx: custom field Shipping');
$json = json_encode($bundle);
check(strpos($json, 'SECRET-VALUE') === false, 'zenx: secrets stripped');
check(strpos($json, 'freightquote') === false, 'zenx: freight flag renamed');
check($bundle['methods'][0]['fields']['source_postcode'] === '62701',
    'zenx: method source from carrier');
check($bundle['methods'][0]['fields']['processing_days'] === 2,
    'zenx: processing days');
check(count($bundle['methods'][0]['selections']) === 2,
    'zenx: category + tag selections');

$target = empty_target();
// Pre-existing unrelated Elite method occupying ref 1.
$target['methods'][] = ['method_ref' => 1, 'admin_title' => 'Existing',
    'method_title' => 'Keep me', 'enabled' => 1];
$plan = zem_plan($bundle, $target);
check($plan['report']['methods']['insert'] === 2, 'zenx plan: 2 inserts');
check($plan['report']['mapping']['zenx:1'] !== 1,
    'zenx plan: ref collision remapped');
$state = zem_apply_ops_to_state($target, $plan['ops']);
check(count($state['methods']) === 3, 'zenx apply: existing kept + 2');
check(count($state['regions']) === 2, 'zenx apply: 2 regions');
check(count($state['carriers']) === 2, 'zenx apply: 2 carriers');
check($state['carriers'][0]['region_ref'] > 0,
    'zenx apply: carrier region_ref is region row id');
check($state['custom_field_name'] === 'Shipping', 'zenx apply: field set');
check(count($state['boxes']) === 1 && $state['boxes'][0]['volume'] == 192,
    'zenx apply: box volume computed');

// Idempotent second run.
$plan2 = zem_plan($bundle, $state);
check($plan2['report']['already_applied'] === true,
    'zenx rerun: ledger fingerprint recognised');
check($plan2['report']['methods']['insert'] === 0
    && $plan2['report']['regions']['insert'] === 0
    && $plan2['report']['selections']['insert'] === 0
    && $plan2['report']['carriers']['insert'] === 0
    && $plan2['report']['boxes']['insert'] === 0,
    'zenx rerun: zero inserts');
$state2 = zem_apply_ops_to_state($state, $plan2['ops']);
check(count($state2['methods']) === 3 && count($state2['regions']) === 2
    && count($state2['selections']) === count($state['selections'])
    && count($state2['carriers']) === 2 && count($state2['boxes']) === 1,
    'zenx rerun: no duplicates');

/* ---------------- Advanced Shipper fixture ---------------- */
$advTables = [
    'advshipper_configs' => [
        ['config_id' => 1, 'config_name' => 'Default', 'default_method' => 1,
            'custom_product_field_name' => 'Shipping',
            'address_not_covered' => 0],
    ],
    'advshipper_method_configs' => [
        ['config_id' => 1, 'method' => 1, 'enabled' => 1,
            'select_products' => 2, 'availability_scheduling' => 0,
            'availability_recurring_mode' => 1, 'usage_limit' => 0],
        ['config_id' => 1, 'method' => 2, 'enabled' => 1,
            'select_products' => 1, 'availability_scheduling' => 0,
            'availability_recurring_mode' => 1, 'usage_limit' => 5],
    ],
    'advshipper_method_admin_titles' => [
        ['config_id' => 1, 'method' => 1, 'language_id' => 1, 'title' => 'Parcel'],
        ['config_id' => 1, 'method' => 2, 'language_id' => 1, 'title' => 'Everything else'],
    ],
    'advshipper_method_titles' => [
        ['config_id' => 1, 'method' => 1, 'language_id' => 1, 'title' => 'Parcel {method_total}'],
        ['config_id' => 1, 'method' => 2, 'language_id' => 1, 'title' => 'Standard'],
    ],
    'advshipper_method_categories' => [
        ['config_id' => 1, 'method' => 1, 'category_order' => 1, 'category_id' => 7],
    ],
    'advshipper_method_manufacturers' => [
        ['config_id' => 1, 'method' => 1, 'manufacturer_order' => 1, 'manufacturer_id' => 3],
    ],
    'advshipper_method_products' => [
        ['config_id' => 1, 'method' => 1, 'product_order' => 1,
            'product_id' => 42, 'product_attributes_id' => 99],
    ],
    'advshipper_method_custom_product_field_values' => [
        ['config_id' => 1, 'method' => 1, 'field_value_order' => 1,
            'field_value' => 'Stock'],
    ],
    'advshipper_region_configs' => [
        ['config_id' => 1, 'method' => 1, 'region' => 1,
            'definition_method' => 1, 'countries_postcodes' => 'US:627*',
            'countries_zones' => '', 'countries_cities' => '',
            'countries_states' => '', 'distance' => 0, 'tax_class' => 1,
            'rates_include_tax' => 0, 'rate_limits_inc' => 2,
            'total_up_price_inc_tax' => 1,
            'table_of_rates' => '<weight>0-5:usps,5-*:ups</weight>',
            'max_weight_per_package' => 70, 'packaging_weights' => '0-*:0.5',
            'surcharge' => '5%'],
        ['config_id' => 1, 'method' => 2, 'region' => 1,
            'definition_method' => 2, 'countries_postcodes' => '',
            'distance' => 25, 'tax_class' => 0, 'rates_include_tax' => 0,
            'rate_limits_inc' => 1, 'total_up_price_inc_tax' => 0,
            'table_of_rates' => '*:9.95', 'max_weight_per_package' => 0,
            'packaging_weights' => '', 'surcharge' => ''],
    ],
    'advshipper_region_titles' => [
        ['config_id' => 1, 'method' => 1, 'region' => 1, 'language_id' => 1,
            'title' => 'Local'],
    ],
    'advshipper_region_admin_titles' => [],
    'advshipper_region_surcharge_titles' => [
        ['config_id' => 1, 'method' => 1, 'region' => 1, 'language_id' => 1,
            'title' => 'Handling'],
    ],
    'advshipper_region_ups_configs' => [
        ['config_id' => 1, 'method' => 1, 'region' => 1,
            'ups_client_id' => 'SECRET-VALUE', 'ups_client_secret' => 'SECRET-VALUE',
            'ups_shipper_number' => 'SECRET-VALUE', 'source_country' => 223,
            'source_city' => 'Springfield', 'source_state' => 'IL',
            'source_postcode' => '62701', 'pickup_method' => '01',
            'packaging' => '02', 'ups_shipping_delay_days' => 1,
            'ups_insurance_enabled' => 1, 'ups_insurance_value' => 500,
            'shipping_service_gnd' => 1, 'shipping_service_3ds' => 1],
    ],
    'advshipper_region_fedex_configs' => [],
    'advshipper_region_usps_configs' => [
        ['config_id' => 1, 'method' => 1, 'region' => 1,
            'client_id' => 'SECRET-VALUE', 'client_secret' => 'SECRET-VALUE',
            'source_country' => 223, 'source_postcode' => '62701',
            'shipping_days_delay' => 1, 'shipping_insurance' => 0,
            'shipping_insurance_value' => 0,
            'domestic_ground_advantage' => 1, 'domestic_priority' => 1],
    ],
    'advshipper_region_freightquote_configs' => [
        ['config_id' => 1, 'method' => 2, 'region' => 1,
            'freightquote_client_id' => 'SECRET-VALUE',
            'freightquote_client_secret' => 'SECRET-VALUE',
            'freightquote_customer_code' => 'SECRET-VALUE',
            'freightquote_delivery_location' => 'Residential',
            'source_country' => 223, 'source_city' => 'Springfield',
            'source_state' => 'IL', 'source_postcode' => '62701',
            'special_requirement_liftgate' => 1,
            'freightquote_shipping_days_delay' => 2,
            'freightquote_maps_api_key' => 'SECRET-VALUE'],
    ],
    'advshipper_boxes_manager' => [
        ['box_id' => 1, 'title' => 'Medium', 'length' => 12, 'width' => 9,
            'height' => 6, 'weight' => 20, 'volume' => 648,
            'box_type' => 'custom_box', 'status' => 1],
    ],
];
$advBundle = zem_bundle_from_advanced($advTables, [
    'language_id' => 1,
    'country_iso' => [223 => 'US'],
    'product_attribute' => [99 => [4, 12]],
]);
check(count($advBundle['methods']) === 2, 'advanced: 2 methods');
check($advBundle['methods'][1]['fields']['fallover'] === 1,
    'advanced: fallover mapped');
check(count($advBundle['methods'][0]['selections']) === 4,
    'advanced: category/manufacturer/product/custom selections');
$productSel = null;
foreach ($advBundle['methods'][0]['selections'] as $sel) {
    if ($sel['selection_type'] === 'product') {
        $productSel = $sel;
    }
}
check($productSel !== null
    && json_decode($productSel['attributes_json'], true) === [4 => 12],
    'advanced: product attribute resolved');
check($advBundle['methods'][0]['regions'][0]['limit_inclusivity'] === 'exclusive',
    'advanced: exclusive limits');
check($advBundle['methods'][1]['regions'][0]['definition_type'] === 'geolocation'
    && $advBundle['methods'][1]['regions'][0]['distance'] == 25,
    'advanced: geolocation region');
$advJson = json_encode($advBundle);
check(strpos($advJson, 'SECRET-VALUE') === false,
    'advanced: credentials never copied');
$ups = $advBundle['methods'][0]['carriers'][0];
check($ups['services'] === 'ups_ground,ups_3_day_select',
    'advanced: UPS services mapped');
check(($ups['config']['declared_value'] ?? 0) == 500
    && ($ups['config']['source_country'] ?? '') === 'US',
    'advanced: declared value + source country');
$freight = $advBundle['methods'][1]['carriers'][0];
check($freight['carrier'] === 'freight'
    && ($freight['config']['liftgate'] ?? 0) === 1
    && ($freight['config']['delivery_location'] ?? '') === 'Residence',
    'advanced: freight config mapped');

$advTarget = empty_target();
$advPlan = zem_plan($advBundle, $advTarget);
$advState = zem_apply_ops_to_state($advTarget, $advPlan['ops']);
check(count($advState['methods']) === 2 && count($advState['regions']) === 2
    && count($advState['selections']) === 4
    && count($advState['carriers']) === 3
    && count($advState['boxes']) === 1,
    'advanced apply: counts');
$advPlan2 = zem_plan($advBundle, $advState);
check($advPlan2['report']['already_applied'] === true
    && $advPlan2['report']['methods']['insert'] === 0
    && $advPlan2['report']['selections']['insert'] === 0
    && $advPlan2['report']['carriers']['insert'] === 0,
    'advanced rerun: idempotent');

// Custom-field conflict is reported, never overwritten.
$conflictTarget = empty_target();
$conflictTarget['custom_field_name'] = 'OtherField';
$conflictPlan = zem_plan($advBundle, $conflictTarget);
$hasConflict = false;
foreach ($conflictPlan['report']['warnings'] as $w) {
    if (strpos($w, 'custom product field') !== false) {
        $hasConflict = true;
    }
}
check($hasConflict, 'conflict: custom field warning');

echo "\n{$checks} checks, " . count($failures) . " failure(s)\n";
exit($failures === [] ? 0 : 1);
