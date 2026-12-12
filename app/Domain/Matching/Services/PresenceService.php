<?php

namespace App\Domain\Matching\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

class PresenceService
{
    public const HEARTBEAT_TTL_SECONDS = 90;

    private const INDEX_KEY = 'presence:active_user_ids';

    public function touch(User $user): void
    {
        Cache::put($this->userKey($user->id), true, self::HEARTBEAT_TTL_SECONDS);

        /** @var array<int, int> $ids */
        $ids = Cache::get(self::INDEX_KEY, []);
        if (! in_array($user->id, $ids, true)) {
            $ids[] = $user->id;
        }

        Cache::put(self::INDEX_KEY, $ids, self::HEARTBEAT_TTL_SECONDS * 2);
    }

    public function isOnline(int $userId): bool
    {
        return Cache::has($this->userKey($userId));
    }

    public function onlineCount(): int
    {
        /** @var array<int, int> $ids */
        $ids = Cache::get(self::INDEX_KEY, []);
        if ($ids === []) {
            return 0;
        }

        $alive = array_values(array_filter(
            $ids,
            fn (int $id): bool => Cache::has($this->userKey($id))
        ));

        Cache::put(self::INDEX_KEY, $alive, self::HEARTBEAT_TTL_SECONDS * 2);

        return count($alive);
    }

    private function userKey(int $userId): string
    {
        return "presence:user:{$userId}";
    }
}
