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
        'print_token' => 'Print agent token',
        'print_token_helper' => 'Put this in API_TOKEN in the config.ini of the print agent at this access point.',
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

    'errors' => [
        'price_changed' => 'The price has changed. The new total is :total. Check it with the customer, then confirm again.',
        'reference_required' => 'Enter the Visa reference number from the receipt.',
        'invalid_split' => 'The cash part must be more than zero and less than the total.',
        'inactive_point' => 'This access point is switched off. Choose another one or ask a supervisor.',
        'event_unavailable' => 'This event, ticket or service is no longer on sale. Choose again.',
        'slot_closed' => 'This time is closed for sale. Choose another time.',
        'sold_out' => 'There are not enough places left.',
    ],
];
