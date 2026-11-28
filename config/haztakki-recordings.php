<?php

declare(strict_types=1);

use Haztakki\Recordings\Models\Recording;
use Haztakki\Recordings\Models\RecordingEvent;
use Haztakki\Recordings\Policies\RecordingPolicy;
use Haztakki\Recordings\RecycleBin\ConfiguredRetention;
use Haztakki\Recordings\RecycleBin\ShowsEveryArchivedItem;

return [

    /*
    |--------------------------------------------------------------------------
    | Models
    |--------------------------------------------------------------------------
    |
    | The models the package uses. Extend the package's own models to add
    | relationships or behaviour, then name your classes here. The user
    | model falls back to the "users" auth provider's model when unset.
    |
    */

    'models' => [
        'recording' => Recording::class,
        'recording_event' => RecordingEvent::class,
        'user' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Tables
    |--------------------------------------------------------------------------
    |
    | The tables recordings and their history live in. Set these before the
    | migrations run.
    |
    */

    'tables' => [
        'recordings' => 'recordings',
        'recording_events' => 'recording_events',
    ],

    /*
    |--------------------------------------------------------------------------
    | Identifier
    |--------------------------------------------------------------------------
    |
    | The identifier recordings and history entries use outside your app,
    | in route model binding, queued jobs and the Recycle Bin's actions.
    | It may be "id", "uuid" or "sqid". Keys inside your app stay ids.
    |
    */

    'identifier' => 'id',

    /*
    |--------------------------------------------------------------------------
    | Tenancy
    |--------------------------------------------------------------------------
    |
    | Name a tenant model, such as a team, to give every recording an owner
    | that is scoped, locked and checked on each change. The resolver says
    | which owner the current request or job is working for. Leave the
    | model unset when the application only has a single owner.
    |
    */

    'tenant' => [
        'model' => null,
        'column' => null,
        'resolver' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Creator
    |--------------------------------------------------------------------------
    |
    | When true, every change needs a signed-in user or recordAs(). Turn it
    | off when changes can come from someone who is not signed in.
    |
    */

    'require_creator' => true,

    /*
    |--------------------------------------------------------------------------
    | Transactions
    |--------------------------------------------------------------------------
    |
    | How many times a change is tried again after a deadlock.
    |
    */

    'transaction_attempts' => 3,

    /*
    |--------------------------------------------------------------------------
    | Authorisation
    |--------------------------------------------------------------------------
    |
    | The policy registered for recordings. The default forwards each check
    | to the policy of the recording's content.
    |
    */

    'policy' => RecordingPolicy::class,

    /*
    |--------------------------------------------------------------------------
    | Recycle Bin
    |--------------------------------------------------------------------------
    |
    | Visibility decides which archived items a person is able to see, and
    | retention decides how many days archived items wait before they're
    | deleted forever, then how long those wait before they're purged.
    | Null keeps archived items, zero purges at once, and an unset or
    | invalid purge delay falls back to the default of 90 days.
    |
    */

    'recycle_bin' => [
        'visibility' => ShowsEveryArchivedItem::class,
        'retention' => ConfiguredRetention::class,
        'archived_retention_in_days' => null,
        'discarded_retention_in_days' => 90,
    ],

];
