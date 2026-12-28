<?php
/** Copy this file to config.php and change the values. */
return [
    // The user name you chose when creating the password file. Nobody else is let in.
    'user' => 'me',

    // The folder on the server that holds the player's index.html, scan.php and tags.php.
    'player' => '/home/USER/music.example.com',

    // Every folder of music. The editor can't touch anything outside them, and rescans use them all.
    'folders' => [
        '/home/USER/music.example.com/library',
    ],

    // MusicBrainz asks programs that use it to give a web or email address in case of problems.
    // It is sent with each lookup. Lookups don't work while this is blank.
    'contact' => '',
];
