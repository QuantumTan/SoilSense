<?php

return [
    /*
    |--------------------------------------------------------------------------
    | ML Crop Classification Service (N-P-K Excluded)
    |--------------------------------------------------------------------------
    */
    'ml_service' => [
        'url' => env('ML_SERVICE_URL', 'http://127.0.0.1:8001'),
        'api_key' => env('ML_SERVICE_API_KEY', ''),
        'timeout_seconds' => (int) env('ML_SERVICE_TIMEOUT', 5),
        'retry_times' => (int) env('ML_SERVICE_RETRIES', 1),
        'low_confidence_threshold' => (float) env('ML_LOW_CONFIDENCE_THRESHOLD', 0.55),
        'circuit_breaker_seconds' => (int) env('ML_CIRCUIT_BREAKER_SECONDS', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Open-Meteo Seasonal Climate Service (Historical Archive 30-Day Analog)
    |--------------------------------------------------------------------------
    */
    'climate' => [
        'open_meteo_archive_url' => env('OPEN_METEO_ARCHIVE_URL', 'https://archive-api.open-meteo.com/v1/archive'),
        'timeout_seconds' => (int) env('OPEN_METEO_ARCHIVE_TIMEOUT', 4),
        'window_days' => (int) env('SEASONAL_CLIMATE_WINDOW_DAYS', 30),
        'cache_ttl_seconds' => (int) env('SEASONAL_CLIMATE_CACHE_TTL', 86400),
        'failure_cooldown_seconds' => (int) env('SEASONAL_CLIMATE_COOLDOWN_SECONDS', 60),
        'default_latitude' => (float) env('DEFAULT_FIELD_LATITUDE', 14.1699),
        'default_longitude' => (float) env('DEFAULT_FIELD_LONGITUDE', 121.2441),
        'default_location_label' => 'Laguna, PH (Default)',
        // Monthly Laguna/Calabarzon climatology fallback when Open-Meteo Archive is unreachable
        'fallback_climatology' => [
            1  => ['temp' => 25.4, 'humidity' => 80.0, 'rainfall' => 42.0],
            2  => ['temp' => 25.9, 'humidity' => 76.0, 'rainfall' => 28.0],
            3  => ['temp' => 27.1, 'humidity' => 73.0, 'rainfall' => 32.0],
            4  => ['temp' => 28.6, 'humidity' => 71.0, 'rainfall' => 44.0],
            5  => ['temp' => 28.9, 'humidity' => 77.0, 'rainfall' => 148.0],
            6  => ['temp' => 28.2, 'humidity' => 81.0, 'rainfall' => 210.0],
            7  => ['temp' => 27.5, 'humidity' => 84.0, 'rainfall' => 265.0],
            8  => ['temp' => 27.5, 'humidity' => 85.0, 'rainfall' => 258.0],
            9  => ['temp' => 27.4, 'humidity' => 84.0, 'rainfall' => 242.0],
            10 => ['temp' => 27.2, 'humidity' => 83.0, 'rainfall' => 215.0],
            11 => ['temp' => 26.7, 'humidity' => 83.0, 'rainfall' => 165.0],
            12 => ['temp' => 25.8, 'humidity' => 82.0, 'rainfall' => 108.0],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | FAO / EcoCrop Physical Guardrails for Kaggle 22-Crop ML Classes
    |--------------------------------------------------------------------------
    | Kaggle Crop_recommendation.csv excludes EC and Soil Moisture. These
    | bounds enforce SoilSense hardware EC, pH, moisture, and temperature gates.
    */
    'guardrails' => [
        'rice' => [
            'display_name' => 'Rice',
            'catalog_alias' => 'Rice',
            'min_ph' => 4.5, 'max_ph' => 9.0, 'max_ec' => 3.0,
            'min_moisture' => 55.0, 'max_moisture' => 95.0,
            'min_temp' => 20.0, 'max_temp' => 36.0,
            'citation' => 'FAO EcoCrop / Paper 29 / PhilRice',
        ],
        'maize' => [
            'display_name' => 'Sweet Corn (Maize)',
            'catalog_alias' => 'Sweet Corn',
            'min_ph' => 5.5, 'max_ph' => 7.5, 'max_ec' => 1.7,
            'min_moisture' => 45.0, 'max_moisture' => 75.0,
            'min_temp' => 18.0, 'max_temp' => 34.0,
            'citation' => 'FAO EcoCrop / CIMMYT',
        ],
        'chickpea' => [
            'display_name' => 'Chickpea',
            'catalog_alias' => null,
            'min_ph' => 6.0, 'max_ph' => 8.5, 'max_ec' => 2.0,
            'min_moisture' => 25.0, 'max_moisture' => 60.0,
            'min_temp' => 15.0, 'max_temp' => 30.0,
            'citation' => 'FAO EcoCrop',
        ],
        'kidneybeans' => [
            'display_name' => 'Kidney Beans',
            'catalog_alias' => 'String Beans',
            'min_ph' => 5.5, 'max_ph' => 7.0, 'max_ec' => 1.0,
            'min_moisture' => 40.0, 'max_moisture' => 70.0,
            'min_temp' => 15.0, 'max_temp' => 28.0,
            'citation' => 'FAO Paper 29',
        ],
        'pigeonpeas' => [
            'display_name' => 'Pigeon Peas',
            'catalog_alias' => null,
            'min_ph' => 5.0, 'max_ph' => 7.5, 'max_ec' => 1.8,
            'min_moisture' => 25.0, 'max_moisture' => 65.0,
            'min_temp' => 18.0, 'max_temp' => 35.0,
            'citation' => 'FAO EcoCrop',
        ],
        'mothbeans' => [
            'display_name' => 'Moth Beans',
            'catalog_alias' => null,
            'min_ph' => 5.5, 'max_ph' => 8.5, 'max_ec' => 2.5,
            'min_moisture' => 20.0, 'max_moisture' => 55.0,
            'min_temp' => 22.0, 'max_temp' => 38.0,
            'citation' => 'FAO EcoCrop',
        ],
        'mungbean' => [
            'display_name' => 'Mungbean',
            'catalog_alias' => 'Mungbean',
            'min_ph' => 4.3, 'max_ph' => 8.3, 'max_ec' => 1.8,
            'min_moisture' => 35.0, 'max_moisture' => 65.0,
            'min_temp' => 21.0, 'max_temp' => 36.0,
            'citation' => 'FAO EcoCrop / DA-BAR',
        ],
        'blackgram' => [
            'display_name' => 'Blackgram',
            'catalog_alias' => null,
            'min_ph' => 6.0, 'max_ph' => 7.8, 'max_ec' => 1.8,
            'min_moisture' => 35.0, 'max_moisture' => 65.0,
            'min_temp' => 22.0, 'max_temp' => 35.0,
            'citation' => 'FAO EcoCrop',
        ],
        'lentil' => [
            'display_name' => 'Lentil',
            'catalog_alias' => null,
            'min_ph' => 5.8, 'max_ph' => 8.0, 'max_ec' => 1.7,
            'min_moisture' => 25.0, 'max_moisture' => 55.0,
            'min_temp' => 15.0, 'max_temp' => 30.0,
            'citation' => 'FAO EcoCrop',
        ],
        'pomegranate' => [
            'display_name' => 'Pomegranate',
            'catalog_alias' => null,
            'min_ph' => 5.5, 'max_ph' => 7.5, 'max_ec' => 3.5,
            'min_moisture' => 30.0, 'max_moisture' => 65.0,
            'min_temp' => 15.0, 'max_temp' => 35.0,
            'citation' => 'FAO EcoCrop',
        ],
        'banana' => [
            'display_name' => 'Banana',
            'catalog_alias' => 'Banana',
            'min_ph' => 4.0, 'max_ph' => 8.4, 'max_ec' => 1.5,
            'min_moisture' => 50.0, 'max_moisture' => 80.0,
            'min_temp' => 23.0, 'max_temp' => 35.0,
            'citation' => 'FAO EcoCrop / PCAARRD',
        ],
        'mango' => [
            'display_name' => 'Mango',
            'catalog_alias' => 'Mango',
            'min_ph' => 4.3, 'max_ph' => 8.5, 'max_ec' => 2.0,
            'min_moisture' => 35.0, 'max_moisture' => 65.0,
            'min_temp' => 22.0, 'max_temp' => 36.0,
            'citation' => 'FAO EcoCrop / DA-BAR',
        ],
        'grapes' => [
            'display_name' => 'Grapes',
            'catalog_alias' => null,
            'min_ph' => 5.5, 'max_ph' => 7.0, 'max_ec' => 1.5,
            'min_moisture' => 35.0, 'max_moisture' => 65.0,
            'min_temp' => 12.0, 'max_temp' => 34.0,
            'citation' => 'FAO Paper 29',
        ],
        'watermelon' => [
            'display_name' => 'Watermelon',
            'catalog_alias' => 'Watermelon',
            'min_ph' => 5.5, 'max_ph' => 7.5, 'max_ec' => 2.0,
            'min_moisture' => 40.0, 'max_moisture' => 70.0,
            'min_temp' => 20.0, 'max_temp' => 35.0,
            'citation' => 'FAO EcoCrop',
        ],
        'muskmelon' => [
            'display_name' => 'Muskmelon',
            'catalog_alias' => null,
            'min_ph' => 6.0, 'max_ph' => 7.2, 'max_ec' => 2.2,
            'min_moisture' => 40.0, 'max_moisture' => 70.0,
            'min_temp' => 22.0, 'max_temp' => 35.0,
            'citation' => 'FAO Paper 29',
        ],
        'apple' => [
            'display_name' => 'Apple',
            'catalog_alias' => null,
            'min_ph' => 5.5, 'max_ph' => 7.0, 'max_ec' => 1.7,
            'min_moisture' => 40.0, 'max_moisture' => 70.0,
            'min_temp' => 10.0, 'max_temp' => 26.0,
            'citation' => 'FAO EcoCrop',
        ],
        'orange' => [
            'display_name' => 'Orange',
            'catalog_alias' => null,
            'min_ph' => 5.5, 'max_ph' => 7.5, 'max_ec' => 1.7,
            'min_moisture' => 40.0, 'max_moisture' => 70.0,
            'min_temp' => 15.0, 'max_temp' => 33.0,
            'citation' => 'FAO Paper 29',
        ],
        'papaya' => [
            'display_name' => 'Papaya',
            'catalog_alias' => 'Papaya',
            'min_ph' => 4.5, 'max_ph' => 8.0, 'max_ec' => 2.0,
            'min_moisture' => 45.0, 'max_moisture' => 75.0,
            'min_temp' => 21.0, 'max_temp' => 35.0,
            'citation' => 'FAO EcoCrop / DA-BAR',
        ],
        'coconut' => [
            'display_name' => 'Coconut',
            'catalog_alias' => 'Coconut',
            'min_ph' => 4.3, 'max_ph' => 8.7, 'max_ec' => 4.0,
            'min_moisture' => 45.0, 'max_moisture' => 80.0,
            'min_temp' => 22.0, 'max_temp' => 35.0,
            'citation' => 'FAO EcoCrop / PCA',
        ],
        'cotton' => [
            'display_name' => 'Cotton',
            'catalog_alias' => null,
            'min_ph' => 5.8, 'max_ph' => 8.0, 'max_ec' => 7.7,
            'min_moisture' => 35.0, 'max_moisture' => 65.0,
            'min_temp' => 20.0, 'max_temp' => 36.0,
            'citation' => 'FAO Paper 29',
        ],
        'jute' => [
            'display_name' => 'Jute',
            'catalog_alias' => null,
            'min_ph' => 5.5, 'max_ph' => 7.5, 'max_ec' => 2.0,
            'min_moisture' => 50.0, 'max_moisture' => 85.0,
            'min_temp' => 22.0, 'max_temp' => 35.0,
            'citation' => 'FAO EcoCrop',
        ],
        'coffee' => [
            'display_name' => 'Coffee',
            'catalog_alias' => 'Coffee',
            'min_ph' => 4.0, 'max_ph' => 8.0, 'max_ec' => 1.5,
            'min_moisture' => 45.0, 'max_moisture' => 75.0,
            'min_temp' => 16.0, 'max_temp' => 30.0,
            'citation' => 'FAO EcoCrop / DA-BAR',
        ],
    ],
];
