<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class AttendanceService
{
    public const STATUSES = [
        'Present' => ['present' => 1],
        'Absent' => ['absent' => 1],
        'Half-day' => ['half_day' => 1],
        'Tardy' => ['present' => 1, 'tardy' => 1],
        'Late' => ['present' => 1, 'late' => 1],
    ];

    public function __construct(private readonly StudentAccess $studentAccess) {}

    public function getFor(User $user): array
    {
        $studentIds = $this->studentAccess->queryFor($user)->pluck('id')->all();
        $query = DB::table('attendance')->whereIn('student_id', $studentIds);
        $out = [];
        foreach ($query->get() as $row) {
            $out[$row->student_id] = [
                'present' => (int) $row->present,
                'absent' => (int) $row->absent,
                'half_day' => (int) $row->half_day,
                'tardy' => (int) $row->tardy,
                'late' => (int) $row->late,
                'total' => (int) $row->total,
                'days' => [],
            ];
        }

        $records = DB::table('attendance_records')
            ->whereIn('student_id', $studentIds)
            ->get(['student_id', 'attendance_date', 'status', 'school_year']);
        $recordCounts = [];
        $studentsWithRecords = [];

        foreach ($records as $record) {
            $studentsWithRecords[$record->student_id] = true;
            if ($record->school_year !== $this->studentAccess->schoolYearForStudent($record->student_id)) {
                continue;
            }
            if (! isset($recordCounts[$record->student_id])) {
                $recordCounts[$record->student_id] = [
                    'present' => 0, 'absent' => 0, 'half_day' => 0, 'tardy' => 0, 'late' => 0, 'total' => 0, 'days' => [],
                ];
            }
            foreach (self::STATUSES[$record->status] ?? [] as $field => $amount) {
                $recordCounts[$record->student_id][$field] += $amount;
            }
            $recordCounts[$record->student_id]['total']++;
            $recordCounts[$record->student_id]['days'][$record->attendance_date] = $record->status;
        }

        foreach (array_keys($studentsWithRecords) as $studentId) {
            $out[$studentId] = $recordCounts[$studentId] ?? [
                'present' => 0, 'absent' => 0, 'half_day' => 0, 'tardy' => 0, 'late' => 0, 'total' => 0, 'days' => [],
            ];
        }

        return $out;
    }

    public function mark(User $user, string $date, array $records): void
    {
        DB::transaction(function () use ($user, $date, $records): void {
            foreach ($records as $studentId => $status) {
                abort_unless(
                    $this->studentAccess->canAccess($user, (string) $studentId),
                    403,
                    'Not allowed to mark attendance for this student.'
                );

                $existingRecord = DB::table('attendance_records')
                    ->where('student_id', $studentId)
                    ->where('attendance_date', $date)
                    ->first(['status', 'school_year']);
                $schoolYear = $this->studentAccess->schoolYearForStudent((string) $studentId);
                abort_if(
                    $existingRecord
                        && $existingRecord->school_year !== null
                        && $existingRecord->school_year !== $schoolYear,
                    409,
                    'This attendance record belongs to a different school year.'
                );
                $existing = $existingRecord->status ?? null;

                $delta = array_fill_keys(['present', 'absent', 'half_day', 'tardy', 'late'], 0);
                foreach (self::STATUSES[$existing] ?? [] as $field => $amount) {
                    $delta[$field] -= $amount;
                }
                foreach (self::STATUSES[$status] as $field => $amount) {
                    $delta[$field] += $amount;
                }

                DB::table('attendance_records')->updateOrInsert(
                    ['student_id' => $studentId, 'attendance_date' => $date],
                    ['status' => $status, 'school_year' => $schoolYear]
                );

                $summary = DB::table('attendance')
                    ->where('student_id', $studentId)
                    ->lockForUpdate()
                    ->first();

                if (! $summary) {
                    DB::table('attendance')->insert(['student_id' => $studentId]);
                    $summary = DB::table('attendance')
                        ->where('student_id', $studentId)
                        ->lockForUpdate()
                        ->first();
                }

                $totals = [];
                foreach ($delta as $field => $amount) {
                    $totals[$field] = max(0, (int) $summary->{$field} + $amount);
                }
                $totals['total'] = (int) $summary->total + ($existing === null ? 1 : 0);

                DB::table('attendance')
                    ->where('student_id', $studentId)
                    ->update($totals);
            }
        });
    }
}
