<?php

declare(strict_types=1);

return [
    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'no-reply@grupizo.local'),
        'name' => env('MAIL_FROM_NAME', 'Grupizo'),
    ],
];
