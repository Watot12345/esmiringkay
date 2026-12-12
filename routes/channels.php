<?php

use App\Domain\Connections\Models\Connection;
use App\Domain\Rooms\Models\Room;
use Illuminate\Support\Facades\Broadcast;

// User private channel for MatchFound, KeepMatched, and personal alerts
Broadcast::channel('user.{id}', function ($user, $id) {
    return (int) $user?->id === (int) $id;
});

// Room private channel for 1:1 live session (chat, WebRTC signaling, activities)
Broadcast::channel('room.{id}', function ($user, $id) {
    if (! $user) {
        return false;
    }

    $room = Room::find($id);
    if (! $room || ! is_null($room->ended_at)) {
        return false;
    }

    return $room->participants()->where('users.id', $user->id)->exists();
});

// Circle 1:1 direct message private channel
Broadcast::channel('connection.{id}', function ($user, $id) {
    if (! $user) {
        return false;
    }

    $connection = Connection::find($id);
    if (! $connection || $connection->status !== 'mutual') {
        return false;
    }

    return (int) $connection->user_a === (int) $user->id
        || (int) $connection->user_b === (int) $user->id;
});

// Plaza presence channel
Broadcast::channel('plaza.{id}', function ($user) {
    return [
        'id' => $user?->id ?? uniqid(),
        'name' => $user?->display_name ?? 'Stranger',
    ];
});
