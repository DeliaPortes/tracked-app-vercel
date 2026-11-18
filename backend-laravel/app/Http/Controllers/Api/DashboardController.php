<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\GradeService;
use App\Services\StudentAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function show(
        Request $request,
        GradeService $gradeService,
        AttendanceService $attendanceService,
        StudentAccess $students
    ): JsonResponse
    {
        $user = $request->user();
        $gradeData = $gradeService->getFor($user)['grades'];
        $attendanceData = $attendanceService->getFor($user);

        if ($user->role === 'teacher') {
            $teacherGrade = DB::table('teachers')
                ->where('id', $user->linked_id)
                ->value('grade');
            $studentIds = DB::table('students')
                ->where('teacher_id', $user->linked_id)
                ->pluck('id');
            $present = $studentIds->sum(fn ($studentId): int => (int) ($attendanceData[$studentId]['present'] ?? 0));
            $attendanceTotal = $studentIds->sum(fn ($studentId): int => (int) ($attendanceData[$studentId]['total'] ?? 0));
            if ($teacherGrade === 'Grade 1') {
                $subjectAverages = collect($gradeData)
                    ->filter(fn (array $_subjects, string $studentId): bool => $studentIds->contains($studentId))
                    ->flatMap(fn (array $subjects): array => array_map(
                        fn (array $scores): ?int => $gradeService->grade1Average($scores),
                        array_values($subjects)
                    ))
                    ->filter(fn (?int $average): bool => $average !== null);
                $classAverage = $subjectAverages->isEmpty()
                    ? 'No grades recorded'
                    : $gradeService->grade1Level((int) round($subjectAverages->avg()))['name'];
            } else {
                $gradeAverages = collect($gradeData)
                    ->filter(fn (array $_subjects, string $studentId): bool => $studentIds->contains($studentId))
                    ->flatMap(fn (array $subjects): array => array_map(
                        fn (array $scores): float => array_sum($scores) / 4,
                        array_values($subjects)
                    ));
                $classAverage = $gradeAverages->isEmpty() ? 0 : (int) round($gradeAverages->avg());
            }

            return response()->json([
                'students' => DB::table('students')
                    ->where('teacher_id', $user->linked_id)
                    ->where('status', 'active')
                    ->count(),
                'classAverage' => $classAverage,
                'attendanceRate' => (int) ($attendanceTotal > 0
                    ? round($present / $attendanceTotal * 100)
                    : 0),
                'unreadMessages' => $this->unreadMessages($user),
            ]);
        }

        if ($user->role === 'admin') {
            $studentAverages = collect($gradeData)->map(function (array $subjects): ?float {
                $scores = array_merge(...array_values($subjects ?: []));

                return $scores === [] ? null : array_sum($scores) / count($scores);
            });
            $schoolScores = collect($gradeData)
                ->flatMap(fn (array $subjects): array => array_merge(...array_values($subjects ?: [])));

            return response()->json([
                'totalStudents' => DB::table('students')->where('status', 'active')->count(),
                'totalTeachers' => DB::table('teachers')->count(),
                'schoolAverage' => $schoolScores->isEmpty() ? 0 : (int) round($schoolScores->avg()),
                'outstanding' => $studentAverages->filter(fn (?float $average): bool => $average !== null && $average >= 90)->count(),
            ]);
        }

        abort_unless($user->role === 'parent', 403, 'Not allowed.');
        $children = DB::table('students')->where('parent_id', $user->linked_id)
            ->orderBy('id')
            ->get();

        return response()->json([
            'children' => $children->map(function (object $child) use ($gradeData, $attendanceData, $students): array {
                    $grades = $gradeData[$child->id] ?? [];
                    $attendance = $attendanceData[$child->id] ?? [];
                    $present = (int) ($attendance['present'] ?? 0);
                    $total = (int) ($attendance['total'] ?? 0);

                return [
                    'id' => $child->id,
                    'name' => $child->name,
                    'grade' => $child->grade,
                    'section' => $child->section,
                    'schoolYear' => $students->schoolYearForStudent($child->id),
                    'grades' => $grades,
                    'attendance' => [
                        'present' => $present,
                        'absent' => (int) ($attendance['absent'] ?? 0),
                        'half_day' => (int) ($attendance['half_day'] ?? 0),
                        'tardy' => (int) ($attendance['tardy'] ?? 0),
                        'late' => (int) ($attendance['late'] ?? 0),
                        'total' => $total,
                        'rate' => $total > 0 ? round($present / $total * 100) : 0,
                    ],
                ];
            })->all(),
            'unreadMessages' => $this->unreadMessages($user),
        ]);
    }

    private function unreadMessages(User $user): int
    {
        return DB::table('messages')
            ->where('to_role', $user->role)
            ->where('to_id', $user->linked_id)
            ->where('is_read', false)
            ->count();
    }
}
