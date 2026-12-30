<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Room;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RoomController extends Controller
{
    public function index(): JsonResponse
    {
        $rooms = Room::orderBy('sort_order')->orderBy('name')->get();

        return $this->successResponse($rooms, 'Data ruang berhasil diambil');
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:50',
        ]);

        $name = trim($validated['name']);

        $existing = Room::withTrashed()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->first();

        if ($existing) {
            if ($existing->trashed()) {
                $existing->restore();
                $existing->update([
                    'name' => $name,
                    'sort_order' => ((int) Room::max('sort_order')) + 1,
                ]);

                return $this->successResponse($existing->fresh(), 'Ruang berhasil ditambahkan', 201);
            }

            return $this->errorResponse('Ruang sudah terdaftar', 422);
        }

        $nextOrder = ((int) Room::max('sort_order')) + 1;

        $room = Room::create([
            'name' => $name,
            'sort_order' => $nextOrder,
        ]);

        return $this->successResponse($room, 'Ruang berhasil ditambahkan', 201);
    }

    public function destroy(string $id): JsonResponse
    {
        $room = Room::find($id);

        if (!$room) {
            return $this->errorResponse('Ruang tidak ditemukan', 404);
        }

        $room->delete();

        return $this->successResponse(null, 'Ruang berhasil dihapus');
    }
}
