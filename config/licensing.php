<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Portal Licensing Server URL
    |--------------------------------------------------------------------------
    |
    | The base URL of the central licensing portal backend.
    |
    */
    'portal_url' => env('LICENSING_PORTAL_URL', 'https://portal.mitrasovapos.my.id'),

    /*
    |--------------------------------------------------------------------------
    | Application Code
    |--------------------------------------------------------------------------
    */
    'app_code' => env('LICENSING_APP_CODE', 'pos'),

    /*
    |--------------------------------------------------------------------------
    | HTTP Request Timeout (seconds)
    |--------------------------------------------------------------------------
    */
    'timeout' => (int) env('LICENSING_TIMEOUT', 10),

    /*
    |--------------------------------------------------------------------------
    | Development / Debug Bypass
    |--------------------------------------------------------------------------
    |
    | If enabled, license checking middleware is bypassed (useful for local
    | automated testing or development without a license active).
    |
    */
    'bypass' => filter_var(env('LICENSING_BYPASS', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Default Business Preset Fallback
    |--------------------------------------------------------------------------
    |
    | Used if no license is stored or when licensing check is bypassed.
    | Options: 'retail', 'confectionery', 'pharmacy'
    |
    */
    'default_business_type' => env('DEFAULT_BUSINESS_TYPE', 'retail'),

    /*
    |--------------------------------------------------------------------------
    | Backup / Fallback Credentials (.env debug fallback)
    |--------------------------------------------------------------------------
    |
    | Used only as fallback if the database table `app_licenses` has no record.
    |
    */
    'backup_key' => env('LICENSING_BACKUP_KEY', null),
    'backup_secret' => env('LICENSING_BACKUP_SECRET', null),
];
