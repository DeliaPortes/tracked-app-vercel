<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StudentAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class GradeDescriptionController extends Controller
{
    public function index(Request $request, StudentAccess $students): JsonResponse
    {
        $studentIds = $students->queryFor($request->user())->select('id');

        return response()->json(DB::table('grade_descriptions')
            ->whereIn('student_id', $studentIds)
            ->orderBy('student_id')
            ->orderBy('quarter')
            ->get());
    }

    public function bulkUpdate(Request $request, StudentAccess $students): JsonResponse
    {
        $data = $request->validate([
            'quarter' => ['required', Rule::in(['Q1', 'Q2', 'Q3', 'Final'])],
            'descriptions' => ['required', 'array', 'min:1'],
            'descriptions.*' => ['nullable', 'string', 'max:2000'],
            'remarks' => ['sometimes', 'array'],
            'remarks.*' => ['nullable', Rule::in(['A', 'B', 'C', 'D', 'E'])],
        ]);

        DB::transaction(function () use ($data, $request, $students): void {
            $studentIds = array_unique(array_merge(
                array_keys($data['descriptions']),
                array_keys($data['remarks'] ?? [])
            ));

            foreach ($studentIds as $studentId) {
                $description = $data['descriptions'][$studentId] ?? '';
                $remark = $data['remarks'][$studentId] ?? null;
                $description ??= '';
                if ($data['quarter'] === 'Final' && array_key_exists($studentId, $data['remarks'] ?? [])) {
                    abort_unless(
                        DB::table('students')->where('id', $studentId)->where('grade', 'Grade 1')->exists(),
                        422,
                        'Final letter grades are only available for Grade 1.'
                    );
                }
                abort_unless(
                    $students->canAccess($request->user(), (string) $studentId),
                    403,
                    'Not allowed.'
                );

                $query = DB::table('grade_descriptions')
                    ->where('student_id', $studentId)
                    ->where('quarter', $data['quarter']);

                $existing = $query->first(['remark', 'description']);
                $remark = array_key_exists($studentId, $data['remarks'] ?? [])
                    ? $remark
                    : $existing?->remark;
                $description = array_key_exists($studentId, $data['descriptions'])
                    ? trim($description)
                    : ($existing?->description ?? '');

                if ($description === '' && $remark === null) {
                    $query->delete();

                    continue;
                }

                DB::table('grade_descriptions')->upsert(
                    [[
                        'student_id' => $studentId,
                        'quarter' => $data['quarter'],
                        'description' => $description,
                        'remark' => $remark,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]],
                    ['student_id', 'quarter'],
                    ['description', 'remark', 'updated_at']
                );
            }
        });

        return response()->json(['message' => 'Grade descriptions saved.']);
    }
}
