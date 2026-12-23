<?php

return [
    'title' => 'Court schedule',
    'navigation' => 'Court schedule',
    'previous' => 'Previous day',
    'next' => 'Next day',
    'time' => 'Time',
    'free' => 'Free',
    'blocked' => 'Blocked',
    'paid' => 'Paid',
    'balance' => 'Balance',
    'empty' => 'No court hours on this day.',
    'actions' => [
        'block' => 'Block time',
        'unblock' => 'Unblock time',
    ],
    'fields' => [
        'court' => 'Court',
        'date' => 'Day',
        'from' => 'From',
        'to' => 'To',
        'to_helper' => 'A time before "From" means after midnight.',
    ],
    'notify' => [
        'blocked' => ':count hour(s) blocked',
        'unblocked' => ':count hour(s) unblocked',
        'skipped' => 'Left as they are because they are booked: :times',
    ],
];
