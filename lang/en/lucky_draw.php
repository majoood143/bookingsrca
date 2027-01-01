<?php

return [
    'singular' => 'Lucky draw',
    'plural' => 'Lucky draws',

    'fields' => [
        'title' => 'Title',
        'title_helper' => 'Shown at the top of the TV screen.',
        'event' => 'Event',
        'event_helper' => 'Leave empty to include everyone checked in on these dates, at any event.',
        'all_events' => 'All events',
        'dates' => 'Dates',
        'draw_date' => 'From',
        'draw_date_to' => 'To',
        'draw_date_to_helper' => 'Same as From for one day. Every checked-in ticket in these dates is one chance; a mobile number can win only once.',
        'prizes' => 'Prizes',
        'prizes_helper' => 'In the order they are drawn. Add a row for each winner, even when the prize is the same.',
        'prize' => 'Prize',
        'entries' => 'In the draw',
        'show_entries' => 'Show number of entries on the TV',
        'show_entries_helper' => 'Turn off to hide how many people are in the draw.',
        'winners' => 'Winners',
        'name' => 'Name',
        'phone' => 'Mobile',
    ],

    'actions' => [
        'run' => 'Run draw',
        'open_screen' => 'Open TV screen',
        'copy_link' => 'Copy TV link',
        'start' => 'Start rolling',
        'stop' => 'Stop and pick winner',
        'remove' => 'Remove (not here)',
        'remove_confirm' => 'Remove :name? They leave the draw and ":prize" is drawn again.',
        'shuffle' => 'Shuffle names',
        'board' => 'Show all winners',
        'idle' => 'Back to names',
    ],

    'run' => [
        'title' => 'Run: :title',
        'next_prize' => 'Next prize',
        'prize_of' => 'Prize :n of :total',
        'all_drawn' => 'Every prize has a winner.',
        'rolling' => 'The names are rolling on the TV. Press Stop when you are ready.',
        'on_screen' => 'On the TV now',
        'no_winners' => 'No winners yet.',
        'removed' => 'Removed',
        'tips' => 'Keyboard: Space starts and stops, S shuffles, W shows the winners.',
    ],

    'notifications' => [
        'winner' => ':name wins :prize',
        'removed' => ':name removed. :prize is open again.',
    ],

    'errors' => [
        'no_prizes_left' => 'Every prize already has a winner. Add a prize to keep drawing.',
        'no_entries' => 'Nobody is left to draw. Visitors appear here once they are checked in.',
    ],

    'screen' => [
        'entries' => 'in the draw',
        'prize_of' => 'Prize :n of :total',
        'drawing' => 'Drawing…',
        'winner' => 'Winner',
        'congrats' => 'Congratulations!',
        'absent' => 'Not here. Drawing this prize again.',
        'absent_stamp' => 'Not here',
        'winners' => 'Winners',
        'waiting' => 'Waiting for checked-in visitors',
        'done' => 'All prizes have been drawn',
        'start' => 'Start screen',
        'start_hint' => 'Tap once to turn on sound and full screen.',
    ],
];
