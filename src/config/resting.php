<?php

return [

    'api_name' => 'Rest API',

    'version' => '1',

    'validation_exception' => \Seier\Resting\Exceptions\ValidationException::class,

    'documentation' => [
        'info' => [
            'description' => null,
            'termsOfService' => null,
            'contact' => null,
            'license' => null,
        ],

        'servers' => [
            [
                'url' => env('APP_URL', 'http://localhost'),
                'description' => 'Local'
            ]
        ],

        'security_schemes' => [],

        'security' => [],
    ],
];
