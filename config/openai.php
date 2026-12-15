<?php

return [

    'api_key' => env('OPENAI_API_KEY'),
    'organization' => env('OPENAI_ORGANIZATION'),

    'project' => env('OPENAI_PROJECT'),

    'base_uri' => env('OPENAI_BASE_URL'),

    'request_timeout' => env('OPENAI_REQUEST_TIMEOUT', 30),

    'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),

    'temperature' => (float) env('OPENAI_TEMPERATURE', 0.7),

    // AI receipt extraction (vision). Monthly cap is per household,
    // per calendar month, counting every attempt that reaches the model.
    'receipt_model' => env('OPENAI_RECEIPT_MODEL', 'gpt-6-luna'),

    'receipt_monthly_limit' => (int) env('AI_RECEIPT_MONTHLY_LIMIT', 100),

    'pricing' => [
        'overrides' => is_array($openAiPricingOverrides = json_decode((string) env('OPENAI_MODEL_PRICING', '{}'), true))
            ? $openAiPricingOverrides
            : [],
    ],
];
