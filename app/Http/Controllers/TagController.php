<?php

namespace App\Http\Controllers;

use App\Models\Tag;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

// The project tags list in Settings: add, rename, recolor, remove.
// Removing one takes it off every project (the pivot cascades).
class TagController extends Controller
{
    public function index()
    {
        return Tag::orderBy('name')->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:tags,name'],
            'color' => ['sometimes', 'regex:'.Tag::COLOR_PATTERN],
        ]);

        return Tag::create([
            'name' => trim($data['name']),
            'color' => strtoupper($data['color'] ?? Tag::DEFAULT_COLORS[Tag::count() % count(Tag::DEFAULT_COLORS)]),
        ]);
    }

    public function update(Request $request, Tag $tag)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255', Rule::unique('tags', 'name')->ignore($tag->id)],
            'color' => ['sometimes', 'regex:'.Tag::COLOR_PATTERN],
        ]);

        $tag->update(array_filter([
            'name' => isset($data['name']) ? trim($data['name']) : null,
            'color' => isset($data['color']) ? strtoupper($data['color']) : null,
        ]));

        return $tag;
    }

    public function destroy(Tag $tag)
    {
        $tag->delete();

        return response()->noContent();
    }
}
