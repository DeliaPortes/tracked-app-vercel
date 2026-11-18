<?php

namespace App\Services;

use App\Jobs\SendPushNotification;
use App\Mail\AcademicAlertMail;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class GradeService
{
    private const GRADE1_LEVELS = [
        ['letter' => 'A', 'value' => 95, 'name' => 'Advancing (Namumukod-tangi)'],
        ['letter' => 'B', 'value' => 85, 'name' => 'Benchmarking (Naipamamalas)'],
        ['letter' => 'C', 'value' => 75, 'name' => 'Connecting (Natutungo)'],
        [
            'letter' => 'D',
            'value' => 65,
            'name' => 'Developing (Nagpapaunlad)',
            'description' => 'Demonstrates emerging skills, understanding, and values; requires regular guidance, practice, and support to improve performance.',
        ],
        [
            'letter' => 'E',
            'value' => 55,
            'name' => 'Emerging (Nagsisimula)',
            'description' => 'Beginning to demonstrate basic skills, understanding, and values; requires close supervision, structured support, and targeted intervention.',
        ],
    ];

    public function __construct(private readonly StudentAccess $studentAccess) {}

    public function getFor(User $user): array
    {
        $query = DB::table('grades as g')
            ->join('students as s', 's.id', '=', 'g.student_id')
            ->select('g.student_id', 'g.subject', 'g.q1', 'g.q2', 'g.q3', 'g.q4', 'g.school_year', 'g.observation');

        if ($user->role !== 'admin') {
            $query->whereIn('s.id', $this->studentAccess->queryFor($user)->select('id'));
        }

        $grades = [];
        $observations = [];
        foreach ($query->get() as $row) {
            $schoolYear = $this->studentAccess->schoolYearForStudent($row->student_id);
            if ($row->school_year !== $schoolYear) {
                continue;
            }
            $grades[$row->student_id][$row->subject] = [
                (int) $row->q1,
                (int) $row->q2,
                (int) $row->q3,
                (int) $row->q4,
            ];
            if ($row->observation !== null && $row->observation !== '') {
                $observations[$row->student_id][$row->subject] = $row->observation;
            }
        }

        return ['grades' => $grades, 'observations' => $observations];
    }

    public function save(User $user, array $grades, array $observations = []): void
    {
        DB::transaction(function () use ($user, $grades, $observations): void {
            foreach ($grades as $studentId => $subjects) {
                abort_unless(
                    $this->studentAccess->canAccess($user, (string) $studentId),
                    403,
                    'Not allowed.'
                );
                $student = DB::table('students')
                    ->where('id', $studentId)
                    ->first(['grade', 'name', 'parent_id']);
                abort_unless($student, 404, 'Student not found.');
                $schoolYear = $this->studentAccess->schoolYearForStudent((string) $studentId);

                foreach ($subjects as $subject => $scores) {
                    $scoreData = array_combine(['q1', 'q2', 'q3', 'q4'], array_values($scores));
                    $existing = $this->gradeQuery((string) $studentId, (string) $subject, $schoolYear)->first();

                    if ($student->grade === 'Grade 1') {
                        foreach ($scoreData as $quarter => $score) {
                            $value = (int) $score;
                            $previousValue = isset($existing->{$quarter}) ? (int) $existing->{$quarter} : null;
                            if ($value > 0
                                && ! in_array($value, [55, 65, 75, 85, 95], true)
                                && $value !== $previousValue) {
                                throw ValidationException::withMessages([
                                    'grades' => ['Grade 1 grades must use one of the descriptive A-E levels.'],
                                ]);
                            }
                        }
                    }

                    $this->storeGrade((string) $studentId, (string) $subject, $schoolYear, $scoreData);

                    foreach ($scoreData as $quarter => $score) {
                        $value = (int) $score;
                        if ($value <= 0) {
                            continue;
                        }
                        $grade1Level = $student->grade === 'Grade 1' ? $this->grade1Level($value) : null;
                        if ($grade1Level
                            ? ! in_array($grade1Level['letter'], ['D', 'E'], true)
                            : $value >= 75) {
                            continue;
                        }

                        $quarterLabel = strtoupper($quarter);
                        $messageSubject = "Academic Alert: {$studentId} - ".ucfirst($subject)." ({$quarterLabel})";
                        $alreadySent = DB::table('messages')
                            ->where('to_role', 'parent')
                            ->where('student_id', $studentId)
                            ->where('subject', $messageSubject)
                            ->exists();
                        if ($alreadySent) {
                            continue;
                        }

                        if (! $student?->parent_id) {
                            continue;
                        }

                        $messageBody = $grade1Level
                            ? "{$student->name} received a descriptive rating of {$grade1Level['name']} in ".ucfirst($subject)." for {$quarterLabel}. {$grade1Level['description']}"
                            : "{$student->name} received a score of {$score} in ".ucfirst($subject)." for {$quarterLabel}, which is below the passing mark of 75.";

                        DB::table('messages')->insert([
                            'from_role' => 'system',
                            'from_id' => 'system',
                            'from_name' => 'TrackEd Alert',
                            'to_role' => 'parent',
                            'to_id' => $student->parent_id,
                            'subject' => $messageSubject,
                            'body' => $messageBody,
                            'date' => now()->toDateString(),
                            'time' => now()->format('h:i A'),
                            'is_read' => false,
                            'student_id' => $studentId,
                        ]);

                        $parentUser = DB::table('users')
                            ->where('role', 'parent')
                            ->where('linked_id', $student->parent_id)
                            ->first(['id', 'email']);

                        if ($parentUser) {
                            if (is_string($parentUser->email) && $parentUser->email !== '') {
                                Mail::to($parentUser->email)->queue(
                                    (new AcademicAlertMail($messageSubject, $messageBody))->afterCommit()
                                );
                            }

                            $deviceIds = DB::table('device_tokens')
                                ->where('user_id', $parentUser->id)
                                ->pluck('id');

                            foreach ($deviceIds as $deviceId) {
                                SendPushNotification::dispatch(
                                    (int) $deviceId,
                                    $messageSubject,
                                    $messageBody,
                                )->afterCommit();
                            }
                        }
                    }
                }
            }

            foreach ($observations as $studentId => $subjects) {
                abort_if(
                    ! DB::table('students')->where('id', $studentId)->exists(),
                    404,
                    'Student not found.'
                );
                abort_unless(
                    $this->studentAccess->canAccess($user, (string) $studentId),
                    403,
                    'Not allowed.'
                );
                $schoolYear = $this->studentAccess->schoolYearForStudent((string) $studentId);
                foreach ($subjects as $subject => $observation) {
                    $existing = $this->gradeQuery((string) $studentId, (string) $subject, $schoolYear)->first(['id']);
                    if ($existing) {
                        DB::table('grades')->where('id', $existing->id)->update(['observation' => trim($observation)]);
                    } else {
                        $this->storeGrade((string) $studentId, (string) $subject, $schoolYear, [
                            'q1' => 0, 'q2' => 0, 'q3' => 0, 'q4' => 0,
                            'observation' => trim($observation),
                        ]);
                    }
                }
            }
        });
    }

    private function storeGrade(string $studentId, string $subject, ?string $schoolYear, array $values): void
    {
        $query = $this->gradeQuery($studentId, $subject, $schoolYear);
        $existing = $query->first(['id']);

        if ($existing) {
            DB::table('grades')->where('id', $existing->id)->update($values);

            return;
        }

        DB::table('grades')->insert([
            'student_id' => $studentId,
            'subject' => $subject,
            'school_year' => $schoolYear,
            ...$values,
        ]);
    }

    private function gradeQuery(string $studentId, string $subject, ?string $schoolYear)
    {
        $query = DB::table('grades')
            ->where('student_id', $studentId)
            ->where('subject', $subject);
        $schoolYear === null
            ? $query->whereNull('school_year')
            : $query->where('school_year', $schoolYear);

        return $query;
    }

    public function grade1Average(array $scores): ?int
    {
        $values = array_map(fn (int $score): int => $this->grade1Level($score)['value'], array_filter(
            array_map('intval', array_slice($scores, 0, 3)),
            fn (int $score): bool => $score > 0
        ));
        if ($values === []) {
            return null;
        }

        return $this->grade1Level((int) round(array_sum($values) / count($values)))['value'];
    }

    public function grade1Level(int $score): array
    {
        $closest = self::GRADE1_LEVELS[0];
        foreach (array_slice(self::GRADE1_LEVELS, 1) as $level) {
            if (abs($level['value'] - $score) < abs($closest['value'] - $score)) {
                $closest = $level;
            }
        }

        return $closest;
    }
}
