<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Room;
use App\Http\Requests\StoreRoomRequest;
use App\Http\Requests\UpdateRoomRequest;
use Illuminate\Http\Request;

class RoomController extends Controller
{
    public function index(Request $request)
    {
        // Allowed for all authenticated users to view rooms (useful for timetable dropdowns)
        return response()->json(['data' => Room::all()]);
    }

    public function store(StoreRoomRequest $request)
    {
        $room = Room::create($request->validated());
        return response()->json(['data' => $room], 201);
    }

    public function show(Room $room)
    {
        return response()->json(['data' => $room]);
    }

    public function update(UpdateRoomRequest $request, Room $room)
    {
        $room->update($request->validated());
        return response()->json(['data' => $room]);
    }

    public function destroy(Request $request, Room $room)
    {
        if (!$request->user()->hasPermission('rooms.manage')) {
            abort(403);
        }
        $room->delete();
        return response()->json(null, 204);
    }
}
