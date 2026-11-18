<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClassController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(
            DB::table('classes')->orderBy('grade')->orderBy('section')->get()
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'grade' => ['required', 'string', 'max:20'],
            'section' => ['required', 'string', 'max:50'],
            'teacherId' => ['sometimes', 'nullable', 'string', 'exists:teachers,id'],
            'year' => ['sometimes', 'nullable', 'string', 'max:20'],
        ]);
        $id = $this->nextClassId();

        DB::table('classes')->insert([
            'id' => $id,
            'grade' => $data['grade'],
            'section' => $data['section'],
            'teacher_id' => $data['teacherId'] ?? null,
            'year' => $data['year'] ?? '2024-2025',
            'school_year_history' => json_encode([$data['year'] ?? '2024-2025'], JSON_THROW_ON_ERROR),
        ]);

        return response()->json(DB::table('classes')->where('id', $id)->first(), 201);
    }

    public function update(Request $request, string $class): JsonResponse
    {
        $record = DB::table('classes')->where('id', $class)->first();
        abort_if(! $record, 404, 'Class not found.');

        $data = $request->validate([
            'teacherId' => ['sometimes', 'nullable', 'string', 'exists:teachers,id'],
            'year' => ['sometimes', 'nullable', 'string', 'max:20'],
        ]);
        abort_if($data === [], 422, 'Nothing to update.');

        $changes = [];
        if (array_key_exists('teacherId', $data)) {
            $changes['teacher_id'] = $data['teacherId'];
        }
        if (array_key_exists('year', $data)) {
            $changes['school_year_history'] = $this->recordSchoolYear($record, $data['year']);
            $changes['year'] = $data['year'];
        }
        DB::table('classes')->where('id', $class)->update($changes);

        return response()->json(DB::table('classes')->where('id', $class)->first());
    }

    public function updateMySchoolYear(Request $request): JsonResponse
    {
        if ($request->user()->role !== 'teacher') {
            return response()->json([
                'error' => 'Only teachers can update their assigned school year.',
            ], 403);
        }

        $data = $request->validate([
            'year' => ['required', 'string', 'regex:/^\d{4}-\d{4}$/'],
        ]);
        $teacherId = (string) $request->user()->linked_id;
        $teacher = DB::table('teachers')
            ->where('id', $teacherId)
            ->first(['grade', 'section']);
        if (! $teacher || ! $teacher->grade || ! $teacher->section) {
            return response()->json(['error' => 'No assigned class was found.'], 403);
        }

        $query = DB::table('classes')
            ->where('grade', $teacher->grade)
            ->where('section', $teacher->section);
        $ownedByAnotherTeacher = (clone $query)
            ->whereNotNull('teacher_id')
            ->where('teacher_id', '<>', $teacherId)
            ->exists();
        if ($ownedByAnotherTeacher) {
            return response()->json(['error' => 'This class is assigned to another teacher.'], 403);
        }

        $class = (clone $query)
            ->where(function ($classes) use ($teacherId): void {
                $classes->where('teacher_id', $teacherId)->orWhereNull('teacher_id');
            })
            ->orderByRaw('CASE WHEN teacher_id = ? THEN 0 ELSE 1 END', [$teacherId])
            ->first();

        if ($class) {
            $history = $this->recordSchoolYear($class, $data['year']);
            DB::table('classes')->where('id', $class->id)->update([
                'year' => $data['year'],
                'school_year_history' => $history,
            ]);
        } else {
            $id = $this->nextClassId();
            DB::table('classes')->insert([
                'id' => $id,
                'grade' => $teacher->grade,
                'section' => $teacher->section,
                'teacher_id' => $teacherId,
                'year' => $data['year'],
                'school_year_history' => json_encode([$data['year']], JSON_THROW_ON_ERROR),
            ]);
        }

        return response()->json(DB::table('classes')
            ->where('grade', $teacher->grade)
            ->where('section', $teacher->section)
            ->where(function ($classes) use ($teacherId): void {
                $classes->where('teacher_id', $teacherId)->orWhereNull('teacher_id');
            })
            ->orderByRaw('CASE WHEN teacher_id = ? THEN 0 ELSE 1 END', [$teacherId])
            ->first());
    }

    public function destroy(string $class): JsonResponse
    {
        DB::table('classes')->where('id', $class)->delete();

        return response()->json(['message' => 'Class deleted.']);
    }

    private function nextClassId(): string
    {
        do {
            $id = 'C'.str_pad((string) random_int(1, 999), 3, '0', STR_PAD_LEFT);
        } while (DB::table('classes')->where('id', $id)->exists());

        return $id;
    }

    private function recordSchoolYear(object $class, ?string $year): string
    {
        $history = json_decode((string) ($class->school_year_history ?? '[]'), true);
        $history = is_array($history) ? array_values(array_filter($history, 'is_string')) : [];
        if ($class->year && ! in_array($class->year, $history, true)) {
            $history[] = $class->year;
        }
        if ($year && ! in_array($year, $history, true)) {
            $history[] = $year;
        }

        return json_encode($history, JSON_THROW_ON_ERROR);
    }
}
