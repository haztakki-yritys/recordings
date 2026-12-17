<?php

declare(strict_types=1);

return [
    'purge' => [
        'discarded' => 'Deleted :count expired item forever.|Deleted :count expired items forever.',
        'would_discard' => ':count expired item would be deleted forever.|:count expired items would be deleted forever.',
        'purged' => 'Purged :count item.|Purged :count items.',
        'would_purge' => ':count item would be purged.|:count items would be purged.',
        'no_types' => "No Recycle Bin types are registered, so archived items are never deleted forever. Register them in a service provider's boot method.",
    ],
];
