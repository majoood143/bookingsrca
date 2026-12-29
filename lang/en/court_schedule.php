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
    'today' => 'Today',
    'now' => 'Now',
    'awaiting_payment' => 'Awaiting payment',
    'summary' => [
        'booked' => 'Booked',
        'hours' => 'h',
        'occupancy' => 'Occupancy',
        'paid' => 'Paid so far',
        'to_collect' => 'To collect at the field',
    ],
    'actions' => [
        'block' => 'Block time',
        'unblock' => 'Unblock time',
        'book_hour' => 'Book this hour',
        'block_hour' => 'Block this hour',
        'unblock_hour' => 'Unblock this hour',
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
