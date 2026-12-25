<?php

return [
    'title' => 'Service Entries',
    'hint' => 'Entries to extra services that require check-in, counted apart from event entries. Cancelled and refunded bookings are left out.',
    'columns' => [
        'service' => 'Service',
        'event' => 'Event',
        'sold' => 'Sold',
        'entered' => 'Entered',
        'unused' => 'Not Used Yet',
        'peak_hour' => 'Busiest Hour',
    ],
    'filters' => [
        'from' => 'Ticket date from',
        'until' => 'Ticket date until',
    ],
];
