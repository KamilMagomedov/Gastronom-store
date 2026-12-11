<?php

return [
    'allowed_emails' => array_values(array_filter(
        array_map(
            'trim',
            explode(
                ',',
                (string) env('FILAMENT_ADMIN_EMAILS', '')
            )
        ),
        static fn (string $email): bool => $email !== ''
    )),
];
