<?php

return [
    'title' => 'Gate Entries',
    'hint' => 'The table shows tickets that entered at least the "Minimum entries" filter (2 by default). The cards follow the event and date filters only.',
    'stats' => [
        'entries' => 'Total Entries',
        'came_in' => 'Visitors Entered',
        'multi_entry' => 'Entered More Than Once',
        'average' => 'Average Entries per Visitor',
        'peak_hour' => 'Busiest Hour',
    ],
    'columns' => [
        'ticket' => 'Ticket',
        'name' => 'Name',
        'phone' => 'Phone',
        'event' => 'Event',
        'ticket_date' => 'Ticket Date',
        'entries' => 'Entries',
        'first_entry' => 'First Entry',
        'last_entry' => 'Last Entry',
    ],
    'filters' => [
        'from' => 'Ticket date from',
        'until' => 'Ticket date until',
        'min_entries' => 'Minimum entries',
    ],
    'actions' => [
        'view_entries' => 'Entry times',
        'download_csv' => 'Download CSV',
    ],
];
