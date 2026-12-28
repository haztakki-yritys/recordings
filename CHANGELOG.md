# Changelog

All notable changes to this package are listed here. Versions before 1.0 may include breaking changes.

## 0.3 (2026-12-28)

### Added

- `HasUlidKey`, in `Haztakki\Recordings\Concerns`, gives your own versions of `Recording` and `RecordingEvent` a ULID for their `id`, with migrations you publish and change. Keys are integers unless you do this. See [ULID keys](README.md#ulid-keys).
- Users and tenants can have ULID keys, whichever type of key recordings have.
- `KeyIdentifier` finds a ULID or UUID key in either case.

### Changed

- Methods that take or return the key of a recording, a user, or a tenant use `int|string` instead of `int`. A class that implements `ResolvesCurrentTenant` keeps working, and one that overrides a method taking a key must accept both types. An integer key given as text, such as from a request, still matches.
- `SqidIdentifier` throws a `LogicException` for a model whose key isn't an integer.

### Fixed

- The `ExistingRecording` rule uses the recording model set in the configuration.
- On a new project, `recordings` is created before `recording_events`, which points at it. The migrations had no dates, so they ran the other way round and stopped with an error.
- `vendor:publish` offers only the migrations your application doesn't have yet, whatever date its own copies were given.

## 0.2 (2026-12-17)

### Added

- Identifier classes. `identifier` in the configuration takes any class that implements `Haztakki\Recordings\Contracts\Identifier`, so an application can show recordings and history entries by any identifier it chooses. See [Identifiers](README.md#identifiers).
- Built-in `KeyIdentifier`, `UuidIdentifier`, `UlidIdentifier`, and `SqidIdentifier`, in `Haztakki\Recordings\Identifiers`.
- `ColumnIdentifier`, a base class for an identifier stored in a column of its own.
- `whereIdentifier()` and `whereIdentifierIn()` scopes on recordings and history entries.

### Changed

- Recordings and history entries are shown by a ULID by default, stored in a new `ulid` column, rather than by their `id`.
- The migrations add only the column the configured identifier stores, such as `ulid` or `uuid`. With `KeyIdentifier` or `SqidIdentifier`, the tables have no identifier column.
- Recordings and history entries no longer get a UUID unless `UuidIdentifier` is configured.
- `identifier()`, `getRouteKey()`, and `getQueueableId()` always return a string, so the key identifier returns `"42"` instead of `42`.
- Changes are no longer credited to the signed-in user automatically. Name who is acting with `recordAs()`, which can now be called without a callback to hold for the rest of the request or job.
- `RecycleBinService::restore()` and `deleteForever()` take the recordings to change, rather than a user and identifiers, and no longer check the policy. Authorise each item before calling them.
- `Recording` and `RecordingEvent` are no longer `#[Unguarded]`. The package writes its rows without mass assignment, so it works either way.
- The translations moved from `lang/en` to `lang/en_GB`.

### Removed

- The `'id'`, `'uuid'`, and `'sqid'` strings for `identifier`. They throw a `LogicException`.
- `HasConfiguredIdentifier::identifierName()`. Use `Recordings::identifier()->name()`.

### Fixed

- PHPStan reports no errors on route model binding with Larastan 3.16 and PHPStan 2.4.
- A `composer.lock` is committed, so CI checks the versions the package was last tested with.

### Upgrading

1. Replace the identifier string in `config/haztakki-recordings.php` with its class. Without one, the identifier is now `UlidIdentifier`, which needs a `ulid` column. See [Identifiers](README.md#switching-after-youve-migrated).

   | Before | After |
   |---|---|
   | `'id'` | `KeyIdentifier::class` |
   | `'uuid'` | `UuidIdentifier::class` |
   | `'sqid'` | `SqidIdentifier::class` |

2. Tables made by 0.1 have a required `uuid` column. If you use `UuidIdentifier`, keep it. Otherwise, drop it from `recordings` and `recording_events` in a migration of your own, or new rows will fail to save:

   ```php
   Schema::table('recordings', function (Blueprint $table): void {
       $table->dropUnique(['uuid']);
       $table->dropColumn('uuid');
   });
   ```

3. Code that compares `identifier()` with an integer should compare with a string.
4. Call `recordAs($request->user())` in a middleware, as [Who made the change](README.md#who-made-the-change) shows, so changes are credited as before.
5. Replace `restore($user, $identifiers)` and `deleteForever($user, $identifiers)` with the recordings the user may change, as [Recycle Bin](README.md#recycle-bin) shows.
6. Set `en_GB` as your fallback locale, or publish the translations for `en`.

## 0.1

First release.
