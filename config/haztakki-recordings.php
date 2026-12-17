<?php

declare(strict_types=1);

use Haztakki\Recordings\Identifiers\UlidIdentifier;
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
    | The models the package uses. Extend the package's own models
    | to add relationships or behaviour, then name your classes
    | here. When the user model is unset, it falls back to
    | the model of the "users" authentication provider.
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
    | The tables recordings and their history live
    | in. Set these before the migrations run.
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
    | The class that names recordings and history entries outside the
    | application, as in route model binding, queued jobs, and the
    | Recycle Bin. Choose one before you migrate, because the
    | migrations add the column a UUID or ULID is stored in.
    |
    */

    'identifier' => UlidIdentifier::class,

    /*
    |--------------------------------------------------------------------------
    | Tenancy
    |--------------------------------------------------------------------------
    |
    | Name a tenant model, such as a team, to give every recording an owner
    | that is scoped, locked, and checked on each change. The resolver
    | says which owner the current request or job works for. Leave
    | the model unset when the application has a single owner.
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
    | When true, every change needs a signed-in user or recordAs(). Turn
    | it off when changes can come from someone who is not signed in.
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
    | The policy registered for recordings. By default it forwards
    | each check to the policy of the content of the recording.
    |
    */

    'policy' => RecordingPolicy::class,

    /*
    |--------------------------------------------------------------------------
    | Recycle Bin
    |--------------------------------------------------------------------------
    |
    | Visibility decides which archived items a person can see. Retention
    | decides how many days archived items wait before they're deleted
    | forever, and how long those then wait before they're purged.
    | Null keeps archived items, zero purges them at once, and
    | an unset or invalid purge delay falls back to 90 days.
    |
    */

    'recycle_bin' => [
        'visibility' => ShowsEveryArchivedItem::class,
        'retention' => ConfiguredRetention::class,
        'archived_retention_in_days' => null,
        'discarded_retention_in_days' => 90,
    ],

];
