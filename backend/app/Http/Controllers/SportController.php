<?php

namespace App\Http\Controllers;

use App\Models\Sport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SportController extends Controller
{
    public function index(): JsonResponse
    {
        $sports = Sport::where('is_active', true)->orderBy('name')->get();

        return response()->json($sports);
    }

    public function show(int $id): JsonResponse
    {
        $sport = Sport::find($id);
        if (! $sport) {
            return response()->json(['detail' => 'Sport not found'], 404);
        }

        return response()->json($sport);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:60|unique:sports,name',
            'slug' => 'nullable|string|max:70|unique:sports,slug',
            'description' => 'nullable|string|max:500',
            'icon_url' => 'nullable|string|max:500',
            'is_active' => 'nullable|boolean',
        ]);

        if (empty($data['slug'])) {
            $data['slug'] = Str::slug($data['name']);
        }

        $sport = Sport::create($data);

        return response()->json($sport, 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $sport = Sport::find($id);
        if (! $sport) {
            return response()->json(['detail' => 'Sport not found'], 404);
        }

        $data = $request->validate([
            'name' => 'sometimes|string|max:60|unique:sports,name,'.$sport->id,
            'slug' => 'sometimes|string|max:70|unique:sports,slug,'.$sport->id,
            'description' => 'nullable|string|max:500',
            'icon_url' => 'nullable|string|max:500',
            'is_active' => 'sometimes|boolean',
        ]);

        $sport->update($data);

        return response()->json($sport);
    }

    public function destroy(int $id): JsonResponse
    {
        $sport = Sport::find($id);
        if (! $sport) {
            return response()->json(['detail' => 'Sport not found'], 404);
        }

        $sport->delete();

        return response()->json(null, 204);
    }
}
