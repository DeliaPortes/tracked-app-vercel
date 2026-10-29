<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AnnouncementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(DB::table('announcements')
            ->whereIn('audience', ['all', $request->user()->role])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string'],
            'audience' => ['sometimes', Rule::in(['all', 'admin', 'teacher', 'parent'])],
            'priority' => ['sometimes', Rule::in(['normal', 'high', 'urgent'])],
        ]);
        $id = DB::table('announcements')->insertGetId([
            'title' => $data['title'],
            'body' => $data['body'],
            'date' => now()->toDateString(),
            'audience' => $data['audience'] ?? 'all',
            'author' => $request->user()->name,
            'author_role' => $request->user()->role,
            'priority' => $data['priority'] ?? 'normal',
        ]);

        return response()->json(DB::table('announcements')->where('id', $id)->first(), 201);
    }

    public function update(Request $request, string $announcement): JsonResponse
    {
        abort_if(! DB::table('announcements')->where('id', $announcement)->exists(), 404, 'Announcement not found.');
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'body' => ['sometimes', 'required', 'string'],
            'audience' => ['sometimes', Rule::in(['all', 'admin', 'teacher', 'parent'])],
            'priority' => ['sometimes', Rule::in(['normal', 'high', 'urgent'])],
        ]);
        abort_if($data === [], 422, 'Nothing to update.');

        DB::table('announcements')->where('id', $announcement)->update($data);

        return response()->json(DB::table('announcements')->where('id', $announcement)->first());
    }

    public function destroy(string $announcement): JsonResponse
    {
        abort_if(! DB::table('announcements')->where('id', $announcement)->exists(), 404, 'Announcement not found.');
        DB::table('announcements')->where('id', $announcement)->delete();

        return response()->json(['message' => 'Announcement deleted.']);
    }
}
