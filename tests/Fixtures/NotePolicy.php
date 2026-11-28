<?php

declare(strict_types=1);

namespace Haztakki\Recordings\Tests\Fixtures;

use Illuminate\Auth\Access\Response;

class NotePolicy
{
    /**
     * @var list<int>
     */
    public static array $restorerKeys = [];

    /**
     * @var list<int>
     */
    public static array $adminKeys = [];

    public function before(User $user): ?bool
    {
        return in_array($user->getKey(), static::$adminKeys, true) ? true : null;
    }

    public function view(User $user, Note $note): Response
    {
        return Response::deny('Notes are private.');
    }

    public function restore(User $user, Note $note): bool
    {
        return in_array($user->getKey(), static::$restorerKeys, true);
    }

    public function forceDelete(User $user, Note $note): bool
    {
        return in_array($user->getKey(), static::$restorerKeys, true);
    }
}
