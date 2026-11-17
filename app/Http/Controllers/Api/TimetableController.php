<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TimetableEntry;
use App\Http\Requests\StoreTimetableEntryRequest;
use App\Http\Requests\UpdateTimetableEntryRequest;
use App\Services\TimetableService;
use Illuminate\Http\Request;

class TimetableController extends Controller
{
    protected $service;

    public function __construct(TimetableService $service)
    {
        $this->service = $service;
    }

    public function index(Request $request)
    {
        if (!$request->user()->hasPermission('timetable.view')) {
            abort(403);
        }
        
        $entries = TimetableEntry::with([
            'room', 
            'teacherAssignment.teacherProfile', 
            'teacherAssignment.unit', 
            'teacherAssignment.classGroup'
        ])->get();

        return response()->json(['data' => $entries]);
    }

    public function store(StoreTimetableEntryRequest $request)
    {
        try {
            $entry = $this->service->createEntry($request->validated());
            return response()->json(['data' => $entry->load('room', 'teacherAssignment.unit')], 201);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function update(UpdateTimetableEntryRequest $request, TimetableEntry $timetableEntry)
    {
        try {
            $entry = $this->service->updateEntry($timetableEntry, $request->validated());
            return response()->json(['data' => $entry->load('room', 'teacherAssignment.unit')]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function destroy(Request $request, TimetableEntry $timetableEntry)
    {
        if (!$request->user()->hasPermission('timetable.manage')) {
            abort(403);
        }
        $this->service->deleteEntry($timetableEntry);
        return response()->json(null, 204);
    }
}

