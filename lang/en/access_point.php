<?php

return [
    'navigation' => [
        'label' => 'Access point',
        'plural' => 'Access points',
    ],

    'section_desc' => 'Where staff sell tickets and admit customers.',

    'fields' => [
        'name_en' => 'Name (English)',
        'name_ar' => 'Name (Arabic)',
        'event' => 'Event',
        'event_helper' => 'Leave empty to sell every published event here.',
        'is_active' => 'Active',
        'is_active_helper' => 'Staff cannot sell at an inactive access point.',
        'has_printer' => 'Has its own ticket printer',
        'has_printer_helper' => 'Tickets sold here print on the printer at this access point.',
        'bookings' => 'Bookings',
        'all_events' => 'All events',
    ],

    'actions' => [
        'new' => 'New access point',
    ],

    'notifications' => [
        'created' => 'Access point created.',
        'updated' => 'Access point saved.',
    ],
];
