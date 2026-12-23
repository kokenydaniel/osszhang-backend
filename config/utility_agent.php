<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Utility document AI extraction
    |--------------------------------------------------------------------------
    |
    | Same vision model family as the AI receipt. Official list price used
    | for the estimate below: $0.10 / 1M input tokens, $0.50 / 1M output
    | tokens (gpt-6-luna). A typical one-page utility bill photo is roughly
    | 2,500 input tokens (prompt + image) and ~400 output tokens, i.e.
    | about $0.00045 per document; a text-extracted PDF is smaller. The
    | hard cap is the monthly per-household document limit (default 30),
    | so the worst-case monthly AI cost per household is roughly
    | 30 * $0.00045 = $0.0135 at list price. Only successful extractions
    | consume the allowance; provider/configuration failures do not.
    */
    'document_model' => env('OPENAI_UTILITY_DOCUMENT_MODEL', env('OPENAI_RECEIPT_MODEL', 'gpt-6-luna')),
    'document_monthly_limit' => (int) env('AI_UTILITY_DOCUMENT_MONTHLY_LIMIT', 30),
    'document_max_kb' => (int) env('AI_UTILITY_DOCUMENT_MAX_KB', 8192),
    'document_pricing_usd_per_million' => [
        'input' => 0.10,
        'output' => 0.50,
        'estimated_input_tokens' => 2500,
        'estimated_output_tokens' => 400,
        'estimated_cost_usd_per_document' => 0.00045,
    ],

    /*
    |--------------------------------------------------------------------------
    | Weather (Open-Meteo, no API key)
    |--------------------------------------------------------------------------
    |
    | Only coarse coordinates (rounded to 2 decimals, ~1 km) or a locality
    | label are ever stored/sent. Heating degree days use an 18 °C base:
    | HDD(day) = max(0, 18 - mean temperature that day).
    */
    'weather' => [
        'forecast_url' => env('OPEN_METEO_FORECAST_URL', 'https://api.open-meteo.com/v1/forecast'),
        'archive_url' => env('OPEN_METEO_ARCHIVE_URL', 'https://archive-api.open-meteo.com/v1/archive'),
        'geocoding_url' => env('OPEN_METEO_GEOCODING_URL', 'https://geocoding-api.open-meteo.com/v1/search'),
        'source_name' => 'Open-Meteo',
        'heating_base_celsius' => 18.0,
        'fresh_ttl_hours' => 6,
        'stale_ttl_days' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Versioned tariff / regulation registry (seeded into the database)
    |--------------------------------------------------------------------------
    |
    | General Hungarian universal-service rules only — never a specific
    | household's provider or contract. A user's own bill/contract values
    | always override these defaults. Source: Government Decree
    | 259/2022. (VII. 21.) on certain universal-service tariffs
    | (Nemzeti Jogszabálytár). Discounted quantities per metering point
    | and year: electricity 2,523 kWh; natural gas 63,645 MJ, i.e. at
    | least 1,729 m3. The discounted year runs 1 Aug – 31 Jul. Unit
    | prices are deliberately not hard-coded here: they depend on the
    | tariff category and are read from the user's own bill/service.
    | The maintenance cron hash-checks the source URL; a changed source
    | only creates a review task, it never rewrites user tariffs.
    */
    'tariffs' => [
        [
            'country' => 'HU',
            'service_type' => 'electricity',
            'provider_name' => null,
            'contract_type' => 'universal',
            'tariff_name' => 'Egyetemes szolgáltatás – kedvezményes mennyiség',
            'effective_from' => '2022-08-01',
            'effective_to' => null,
            'status' => 'active',
            'source_name' => '259/2022. (VII. 21.) Korm. rendelet (Nemzeti Jogszabálytár)',
            'source_url' => 'https://njt.hu/jogszabaly/2022-259-20-22',
            'values' => [
                'discountedLimitAnnual' => 2523,
                'unit' => 'kWh',
                'quotaPeriodStartMonth' => 8,
                'quotaPeriodStartDay' => 1,
            ],
        ],
        [
            'country' => 'HU',
            'service_type' => 'gas',
            'provider_name' => null,
            'contract_type' => 'universal',
            'tariff_name' => 'Egyetemes szolgáltatás – kedvezményes mennyiség',
            'effective_from' => '2022-08-01',
            'effective_to' => null,
            'status' => 'active',
            'source_name' => '259/2022. (VII. 21.) Korm. rendelet (Nemzeti Jogszabálytár)',
            'source_url' => 'https://njt.hu/jogszabaly/2022-259-20-22',
            'values' => [
                'discountedLimitAnnual' => 1729,
                'unit' => 'm³',
                'discountedLimitAnnualMj' => 63645,
                'quotaPeriodStartMonth' => 8,
                'quotaPeriodStartDay' => 1,
            ],
        ],
    ],
];
