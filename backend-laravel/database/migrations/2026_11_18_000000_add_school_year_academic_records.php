<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('classes', function (Blueprint $table): void {
            $table->text('school_year_history')->nullable();
        });
        Schema::table('grades', function (Blueprint $table): void {
            $table->string('school_year', 20)->nullable();
            $table->text('observation')->nullable();
        });
        Schema::table('attendance_records', function (Blueprint $table): void {
            $table->string('school_year', 20)->nullable();
        });

        DB::table('classes')->orderBy('id')->chunk(500, function ($classes): void {
            foreach ($classes as $class) {
                $years = $class->year ? [$class->year] : [];
                DB::table('classes')->where('id', $class->id)->update([
                    'school_year_history' => json_encode($years, JSON_THROW_ON_ERROR),
                ]);
            }
        });

        DB::table('students')->orderBy('id')->chunk(500, function ($students): void {
            foreach ($students as $student) {
                $class = DB::table('classes')
                    ->where('grade', $student->grade)
                    ->where('section', $student->section)
                    ->where(function ($query) use ($student): void {
                        $query->where('teacher_id', $student->teacher_id)
                            ->orWhereNull('teacher_id');
                    })
                    ->orderByRaw('CASE WHEN teacher_id = ? THEN 0 ELSE 1 END', [$student->teacher_id])
                    ->first(['year']);
                if (! $class?->year) {
                    continue;
                }

                DB::table('grades')
                    ->where('student_id', $student->id)
                    ->whereNull('school_year')
                    ->update(['school_year' => $class->year]);
                DB::table('attendance_records')
                    ->where('student_id', $student->id)
                    ->whereNull('school_year')
                    ->update(['school_year' => $class->year]);
            }
        });

        Schema::table('grades', function (Blueprint $table): void {
            $table->dropUnique('grades_student_subject_unique');
            $table->unique(['student_id', 'subject', 'school_year'], 'grades_student_subject_year_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException(
            'This migration stores school-year history and cannot be rolled back without deleting academic data.'
        );
    }
};
