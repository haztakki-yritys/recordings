# Recordings

## Introduction

Recordings gives your Eloquent models a complete history. Every edit becomes a new version, attributed to the user who made it, and nothing is lost until it leaves the Recycle Bin.

```php
$recording = $recordings->record(new Post(['title' => 'Draft']));

$recordings->revise($recording, ['title' => 'Final']);
```

## Installation

```bash
composer require haztakki-yritys/recordings

php artisan vendor:publish --tag="haztakki-recordings-config"
php artisan vendor:publish --tag="haztakki-recordings-migrations"
php artisan migrate
```

Set the table names, the identifier, and tenancy in the configuration before you migrate. Recordings and your recordable models have integer keys, unless you change the migrations for [ULID keys](#ulid-keys). Users and tenants can have either.

## Usage

### Recordable models

Implement `Versioned` and use the `Recordable` trait. Your table needs no extra columns.

```php
use Haztakki\Recordings\Concerns\Recordable;
use Haztakki\Recordings\Contracts\Versioned;

class Post extends Model implements Versioned
{
    use Recordable;
}
```

Recordable models only change through `RecordingService`, so saving or deleting one directly throws a `LogicException`. The package writes its own rows whether or not mass assignment is guarded.

```php
$post->recording;

$recording->recordableAs(Post::class);
```

### Recording

```php
$recording = $recordings->record(new Post(['title' => 'Draft']));

$reply = $recordings->record(new Comment(['body' => 'Looks good']), parent: $recording);
```

### Revising

Changing a versioned column makes a new version. Nothing happens if nothing changed.

```php
$recordings->revise($recording, ['title' => 'Final']);
```

Excluded columns update the current version instead of making a new one. Each change still appears in the history.

```php
#[ExcludeFromHistory(['view_count'])]
class Post extends Model implements Versioned
```

### Rolling back

```php
$recordings->rollBackTo($recording, $event);
```

### History

```php
$recording->events()
    ->chronologically()
    ->get();

$event->action;    // RecordingAction::Updated
$event->creator;   // the user who made the change
$event->payload;   // what changed
```

### Who made the change

Say who is making each change. Name the signed-in user once for the whole request, in a middleware of your own:

```php
public function handle(Request $request, Closure $next): Response
{
    if ($request->user() !== null) {
        $this->recordingService->recordAs($request->user());
    }

    return $next($request);
}
```

Jobs dispatched during the request are credited to the same user. Elsewhere, name someone for a callback, or credit nobody:

```php
$recordings->recordAs($user, fn () => $recordings->archive($recording));

$recordings->recordAsSystem(fn () => $recordings->archive($recording));
```

Changes with no creator throw, unless you turn off `require_creator`.

Add details to every event written inside a callback:

```php
$recordings->withEventDetails(['source' => 'import'], fn () => ...);
```

### Trees

```php
$recordings->move($reply, $otherRecording);

$recordings->move($reply, null); // to the top level
```

### Ordering

```php
$recordings->place([$first, $second], position: 0);

$recordings->touch($recording->getKey(), Post::class);
```

`touch` marks a recording as recently active without writing history.

### Archiving

Archiving takes a recording and everything under it out of view. Restoring brings them all back.

```php
$recordings->archive($recording);

$recordings->restore($recording);
```

### Recycle Bin

The Recycle Bin lists each archived item once. Anything archived along with it comes back when it's restored. Register types in a service provider's `boot` method, so the purge command sees them too.

```php
$recycleBin->register(Post::class, Lang::get('posts.post'));

$recycleBin->archivedRootsVisibleTo($user)->paginate(); // what $user may see

$recycleBin->restore($recordings);

$recycleBin->deleteForever($recordings, reason: 'Duplicate');
```

`restore()` and `deleteForever()` don't check who may make the change, so authorise each item first, such as in a form request. Items that have left the Recycle Bin are skipped.

```php
$recordings = $recycleBin->archivedRootsVisibleTo($user)
    ->whereIdentifierIn($request->validated('items'))
    ->get()
    ->filter(fn (Recording $recording): bool => $user->can('restore', $recording));
```

Items deleted forever wait 90 days before they're purged, and can be recovered until then.

```php
$recordings->recoverDiscarded($recording);
```

Archived items can also be deleted forever automatically.

```php
'recycle_bin' => [
    'archived_retention_in_days' => 30,
    'discarded_retention_in_days' => 90,
],
```

Implement `DecidesRecycleBinVisibility` to choose who sees which items, or `DecidesRecycleBinRetention` to set retention per tenant.

```php
class OwnArchivedItems implements DecidesRecycleBinVisibility
{
    public function limitToVisible(Builder $query, Model $user): void
    {
        $query->where('creator_id', $user->getKey());
    }
}
```

### Purging

The purge removes rows, versions, history, and stored files for good.

```php
Schedule::command('recordings:purge')->daily();
```

```bash
php artisan recordings:purge --dry-run
```

Models that store files remove them once the purge commits.

```php
class Upload extends Model implements Versioned, PurgesPhysicalStorage
{
    use Recordable;

    public function purgePhysicalStorage(): void
    {
        Storage::delete($this->path);
    }
}
```

### Links

Links belong to the recording, so they survive every new version. Links to archived recordings are kept for when they're restored, and purging removes them. Define links in a service provider's `boot` method too.

```php
$links->define('post.tags', new RecordingLink(
    from: Post::class,
    to: Tag::class,
    table: 'post_tag',
    fromColumn: 'post_id',
    toColumn: 'tag_id',
));

$links->sync('post.tags', $recording, $tagKeys);

$links->linked('post.tags', $recording)->get();

$links->linkedToEach('post.tags', $posts);

$links->withCount('post.tags', $query, as: 'tags_count');
```

### Querying

Queries only return active recordings.

```php
Recordings::recordings()
    ->ofType(Post::class)
    ->get();

Recordings::recordings()
    ->onlyArchived()
    ->get();

Recordings::recordings()
    ->onlyDiscarded()
    ->get();

Recordings::recordings()
    ->withInactive()
    ->inTree($recording)
    ->get();
```

```php
$recording->isActive();
$recording->isArchived();
$recording->isDiscarded();
$recording->isA(Post::class);

$recording->parent;
$recording->children;
$recording->root;
$recording->creator;
```

### ULID keys

The `id` of recordings and history entries is an integer. To make it a ULID, publish the migrations and change these lines in both of them before you migrate:

| Change | To |
|---|---|
| `$table->id()` | `$table->ulid('id')`, then `$table->primary('id')` on a line of its own |
| `$table->foreignId(…)` | `$table->foreignUlid(…)` |
| `$table->unsignedBigInteger(…)` | `$table->ulid(…)` |

Leave `foreignIdFor()` as it is, as it follows the key of your user and tenant models. The primary key needs its own line because the table points at itself, and Postgres wants the key first.

Then make your own version of both models with `HasUlidKey`:

```php
use Haztakki\Recordings\Concerns\HasUlidKey;
use Haztakki\Recordings\Models\Recording as BaseRecording;

final class Recording extends BaseRecording
{
    use HasUlidKey;
}
```

Do the same with `RecordingEvent`, and name both in the configuration:

```php
'models' => [
    'recording' => App\Models\Recording::class,
    'recording_event' => App\Models\RecordingEvent::class,
],
```

From then on, use your own models wherever your application names them, such as in a route's type hints or a query. The package's own still expect integers, and would read a ULID as the wrong number.

Use `HasUlidKey` on these two rather than Laravel's own `HasUlids`, as PHP stops with an error when both say how a model is found from a route.

Every recordable model needs ULID keys too, such as with Laravel's `HasUlids` and a `$table->ulid('id')->primary()` column, and so do the columns of a [link's](#links) table. Recording a model with the other type of key throws a `LogicException`.

ULIDs are written in lower case. With `KeyIdentifier`, they're also what your application shows, in either case, so the tables need no second column.

History is read in the order of its keys. ULIDs made by one process always go up. Two servers whose clocks disagree could write entries for the same recording a few milliseconds out of order, so keep their clocks in step.

Tables that already have rows need a migration of your own, which changes their keys and every column that points at them.

### Identifiers

Recordings and history entries appear outside your application by an identifier, in route model binding, queued jobs, the Recycle Bin, and the `exists` rule. You choose what that identifier is with a class in the configuration. Set it before you migrate, because the migrations add the column a UUID or ULID is stored in.

```php
use Haztakki\Recordings\Identifiers\UlidIdentifier;

'identifier' => UlidIdentifier::class,
```

| Class | Looks like | Stored in |
|---|---|---|
| `UlidIdentifier` | `01JFX3…` | A `ulid` column. It's the default. |
| `KeyIdentifier` | `42`, or the ULID your keys are | Nothing |
| `UuidIdentifier` | `019ae4d2-…` | A `uuid` column |
| `SqidIdentifier` | `Lk3x9vQp` | Nothing. It's made from the `id`. |

All four are in `Haztakki\Recordings\Identifiers`. The `id` always stays the key inside your application. `SqidIdentifier` needs integer keys, and throws a `LogicException` with ULIDs.

```php
$recording->identifier();

Recordings::recordings()
    ->whereIdentifier($value)
    ->first();

Recordings::recordings()
    ->whereIdentifierIn($values)
    ->get();

Recording::keysFromIdentifiers($values);
```

A value that can't be an identifier matches nothing, rather than throwing.

#### Switching after you've migrated

A UUID or ULID needs its column on both tables. Add it in a migration of your own, and fill it for the rows that already exist:

```php
Schema::table('recordings', function (Blueprint $table): void {
    $table->ulid()->nullable()->unique()->after('id');
});

DB::table('recordings')
    ->whereNull('ulid')
    ->lazyById()
    ->each(function (object $recording): void {
        DB::table('recordings')
            ->where('id', $recording->id)
            ->update(['ulid' => (string) Str::ulid()]);
    });
```

Do the same for `recording_events`. New rows get their identifier automatically.

#### Writing your own identifier

When the identifier is stored in a column, extend `ColumnIdentifier`:

```php
use Haztakki\Recordings\Identifiers\ColumnIdentifier;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Str;

class PublicIdIdentifier extends ColumnIdentifier
{
    public function defineColumn(Blueprint $table): void
    {
        $table->ulid($this->column())->unique();
    }

    protected function column(): string
    {
        return 'public_id';
    }

    protected function generate(): string
    {
        return (string) Str::ulid();
    }

    protected function isValid(string $identifier): bool
    {
        return Str::isUlid($identifier);
    }
}
```

Anything else implements `Haztakki\Recordings\Contracts\Identifier`:

- `name()` is the name a route can use as its binding field, such as `{recording:public_id}`.
- `for()` returns a model's identifier.
- `scope()` narrows a query to the model with that identifier, and `scopeMany()` to the models with any of them. A value that can't be an identifier must match nothing, rather than throw.
- `assign()` runs as a recording or history entry is created, to fill in its identifier.

### Tenancy

```php
'tenant' => [
    'model' => Team::class,
    'resolver' => CurrentTeam::class,
],
```

Every recording then belongs to one team. Queries, trees, and links never cross into another.

```php
Recordings::recordings()
    ->withoutTenant()
    ->get();

$tenancy->runAs($team->getKey(), fn () => ...);
```

### Authorisation

You don't need a policy for recordings. Each check is passed to the policy of the model the recording holds.

Neither `RecordingService` nor the Recycle Bin checks permissions, so authorise before you call them.

```php
Gate::allows('restore', $recording); // PostPolicy::restore()
```

### Validation

```php
'tags.*' => [RecordingRules::exists(Tag::class)],

'title' => [RecordingRules::unique(Post::class, 'title', ignore: $recording)],
```

`exists()` takes the configured identifier, whichever one your application shows. A value that can't be an identifier fails validation.

### Events

`RecycleBinChanged` is dispatched after each Recycle Bin change, and `RecordingsPurging` just before rows are purged.

### Configuration

```php
'models' => [
    'recording' => Recording::class,
    'recording_event' => RecordingEvent::class,
    'user' => null,
],

'tables' => [
    'recordings' => 'recordings',
    'recording_events' => 'recording_events',
],

'identifier' => UlidIdentifier::class,

'require_creator' => true,

'transaction_attempts' => 3,

'policy' => RecordingPolicy::class,
```

Nothing is final, so any class can be extended.

### Translations

The package's strings are in `en_GB`. Set it as your fallback locale, or publish them to add your own locales.

```bash
php artisan vendor:publish --tag="haztakki-recordings-translations"
```

## Changes

See the [changelog](CHANGELOG.md).

## Testing

```bash
composer test

composer test:ulid # with ULID keys

composer test:all # both, on every database
```

## Licence

The MIT License (MIT). Please see the [licence file](LICENSE.md) for more information.
