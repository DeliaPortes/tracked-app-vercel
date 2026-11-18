<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotification;
use App\Mail\AcademicAlertMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ApiAcademicRecordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_deployment_migrations_tolerate_existing_attachment_and_school_year_columns(): void
    {
        foreach ([
            '2026_11_16_000000_add_message_attachment_metadata.php',
            '2026_11_17_000000_add_message_attachment_data.php',
            '2026_11_18_000000_add_school_year_academic_records.php',
        ] as $migrationFile) {
            $migration = require database_path('migrations/'.$migrationFile);
            $migration->up();
        }

        $this->assertTrue(Schema::hasColumn('messages', 'attachment_name'));
        $this->assertTrue(Schema::hasColumn('messages', 'attachment_data'));
        $this->assertTrue(Schema::hasColumn('classes', 'school_year_history'));
        $this->assertTrue(Schema::hasColumn('grades', 'school_year'));
    }

    public function test_teacher_and_parent_only_receive_linked_students_and_grades(): void
    {
        $this->seedClassroom();
        $this->makeStudent('S001', 'T001', 'P001', 'Child One');
        $this->makeStudent('S002', 'T002', 'P002', 'Child Two');
        DB::table('grades')->insert([
            ['student_id' => 'S001', 'subject' => 'math', 'q1' => 80, 'q2' => 81, 'q3' => 82, 'q4' => 83],
            ['student_id' => 'S002', 'subject' => 'math', 'q1' => 60, 'q2' => 61, 'q3' => 62, 'q4' => 63],
        ]);

        $teacher = $this->makeUser('teacher', 'T001', 'teacher@example.test');
        $this->getJson('/api/students', $this->auth($teacher))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', 'S001');
        Auth::forgetGuards();
        $this->getJson('/api/grades', $this->auth($teacher))
            ->assertOk()
            ->assertExactJson([
                'grades' => ['S001' => ['math' => [80, 81, 82, 83]]],
                'observations' => [],
            ]);
        Auth::forgetGuards();

        $parent = $this->makeUser('parent', 'P001', 'parent@example.test');
        $this->getJson('/api/students', $this->auth($parent))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', 'S001');
        Auth::forgetGuards();
        $this->getJson('/api/grades', $this->auth($parent))
            ->assertOk()
            ->assertExactJson([
                'grades' => ['S001' => ['math' => [80, 81, 82, 83]]],
                'observations' => [],
            ]);
    }

    public function test_teacher_cannot_read_or_change_another_teachers_student(): void
    {
        $this->seedClassroom();
        $this->makeStudent('S002', 'T002', 'P002', 'Child Two');
        $teacher = $this->makeUser('teacher', 'T001', 'teacher@example.test');
        $headers = $this->auth($teacher);

        $this->getJson('/api/students/S002', $headers)
            ->assertForbidden()
            ->assertExactJson(['error' => 'Not allowed.']);
        Auth::forgetGuards();
        $this->putJson('/api/grades/S002/math', ['q1' => 50, 'q2' => 0, 'q3' => 0, 'q4' => 0], $headers)
            ->assertForbidden();

        $this->assertDatabaseMissing('grades', ['student_id' => 'S002']);
    }

    public function test_parent_can_only_read_linked_child_records_and_cannot_write_academic_data(): void
    {
        $this->seedClassroom();
        $this->makeStudent('S001', 'T001', 'P001', 'Child One');
        $this->makeStudent('S002', 'T002', 'P002', 'Child Two');
        DB::table('grades')->insert([
            ['student_id' => 'S001', 'subject' => 'math', 'q1' => 80, 'q2' => 81, 'q3' => 82, 'q4' => 83],
            ['student_id' => 'S002', 'subject' => 'math', 'q1' => 60, 'q2' => 61, 'q3' => 62, 'q4' => 63],
        ]);
        DB::table('attendance_records')->insert([
            ['student_id' => 'S001', 'attendance_date' => '2026-10-27', 'status' => 'Present'],
            ['student_id' => 'S002', 'attendance_date' => '2026-10-27', 'status' => 'Absent'],
        ]);

        $parent = $this->makeUser('parent', 'P001', 'parent@example.test');
        $headers = $this->auth($parent);

        $this->getJson('/api/students', $headers)
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', 'S001');
        Auth::forgetGuards();
        $this->getJson('/api/students/S002', $headers)->assertForbidden();
        Auth::forgetGuards();
        $this->getJson('/api/grades', $headers)
            ->assertOk()
            ->assertExactJson([
                'grades' => ['S001' => ['math' => [80, 81, 82, 83]]],
                'observations' => [],
            ]);
        Auth::forgetGuards();
        $this->getJson('/api/attendance', $headers)
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonMissingPath('S002');
        Auth::forgetGuards();

        $this->putJson('/api/grades/S002/math', [
            'q1' => 1, 'q2' => 1, 'q3' => 1, 'q4' => 1,
        ], $headers)->assertForbidden();
        Auth::forgetGuards();
        $this->putJson('/api/grades/bulk', [
            'S001' => ['math' => [90, 90, 90, 90]],
        ], $headers)->assertForbidden();
        Auth::forgetGuards();
        $this->postJson('/api/attendance/mark', [
            'date' => '2026-10-28',
            'records' => ['S001' => 'Absent'],
        ], $headers)->assertForbidden();

        $this->assertDatabaseHas('grades', [
            'student_id' => 'S001',
            'subject' => 'math',
            'q1' => 80,
        ]);
        $this->assertDatabaseHas('grades', [
            'student_id' => 'S002',
            'subject' => 'math',
            'q1' => 60,
        ]);
        $this->assertDatabaseMissing('attendance_records', [
            'student_id' => 'S001',
            'attendance_date' => '2026-10-28',
        ]);
    }

    public function test_unrecognized_role_is_denied_student_scope_by_default(): void
    {
        $this->seedClassroom();
        $this->makeStudent('S001', 'T001', 'P001', 'Child One');
        $user = $this->makeUser('observer', 'X001', 'observer@example.test');

        $this->getJson('/api/students', $this->auth($user))
            ->assertOk()
            ->assertExactJson([]);
        Auth::forgetGuards();
        $this->getJson('/api/students/S001', $this->auth($user))
            ->assertForbidden();
    }

    public function test_teacher_can_add_student_only_to_assigned_class(): void
    {
        $this->seedClassroom();
        $teacher = $this->makeUser('teacher', 'T001', 'teacher@example.test');
        $headers = $this->auth($teacher);

        $this->postJson('/api/students', [
            'name' => 'New Student',
            'grade' => 'Grade 1',
            'section' => 'Sampaguita',
            'gender' => 'F',
            'contact' => '09170000000',
        ], $headers)
            ->assertCreated()
            ->assertJsonPath('teacher_id', 'T001');

        $this->assertDatabaseHas('attendance', [
            'student_id' => $this->latestStudentId(),
            'total' => 0,
        ]);
        $this->assertDatabaseHas('grades', [
            'student_id' => $this->latestStudentId(),
            'subject' => 'math',
        ]);

        Auth::forgetGuards();
        $this->postJson('/api/students', [
            'name' => 'Out of Class',
            'grade' => 'Grade 2',
            'section' => 'Rosal',
            'gender' => 'M',
            'contact' => '09170000001',
        ], $headers)
            ->assertForbidden();
    }

    public function test_teacher_grade_entry_creates_one_parent_alert_for_a_failing_score(): void
    {
        $this->seedClassroom();
        $this->makeStudent('S002', 'T002', 'P002', 'Child Two');
        $parent = $this->makeUser('parent', 'P002', 'parent2@example.test');
        $device = $parent->deviceTokens()->create([
            'token' => 'parent-device-token',
            'token_hash' => hash('sha256', 'parent-device-token'),
            'platform' => 'android',
        ]);
        Queue::fake();
        Mail::fake();
        $teacher = $this->makeUser('teacher', 'T002', 'teacher2@example.test');
        $payload = ['q1' => 60, 'q2' => 80, 'q3' => 80, 'q4' => 80];

        $this->putJson('/api/grades/S002/math', $payload, $this->auth($teacher))
            ->assertOk()
            ->assertJsonPath('scores.0', 60);
        Queue::assertPushed(SendPushNotification::class, fn (SendPushNotification $job): bool => $job->deviceId === $device->id
            && $job->title === 'Academic Alert: S002 - Math (Q1)');
        Mail::assertQueued(AcademicAlertMail::class, fn (AcademicAlertMail $mail): bool => $mail->hasTo('parent2@example.test')
            && $mail->alertTitle === 'Academic Alert: S002 - Math (Q1)'
            && str_contains($mail->alertBody, 'score of 60')
            && str_contains($mail->render(), 'score of 60'));
        $this->assertDatabaseHas('messages', [
            'to_role' => 'parent',
            'to_id' => 'P002',
            'student_id' => 'S002',
        ]);

        Auth::forgetGuards();
        $this->putJson('/api/grades/S002/math', $payload, $this->auth($teacher))->assertOk();
        $this->assertDatabaseCount('messages', 1);
        Queue::assertPushed(SendPushNotification::class, 1);
        Mail::assertQueued(AcademicAlertMail::class, 1);
    }

    public function test_grade_one_uses_descriptive_levels_and_preserves_legacy_scores(): void
    {
        $this->seedClassroom();
        $this->makeStudent('S001', 'T001', 'P001', 'Child One');
        $this->makeStudent('S003', 'T001', 'P001', 'Child Three');
        DB::table('grades')->insert([
            'student_id' => 'S003',
            'subject' => 'math',
            'q1' => 88,
            'q2' => 90,
            'q3' => 87,
            'q4' => 91,
        ]);
        $this->makeUser('parent', 'P001', 'parent@example.test');
        $teacher = $this->makeUser('teacher', 'T001', 'teacher@example.test');
        Queue::fake();
        Mail::fake();

        $this->putJson('/api/grades/S001/math', [
            'q1' => 90, 'q2' => 85, 'q3' => 75, 'q4' => 0,
        ], $this->auth($teacher))->assertUnprocessable();
        $this->assertDatabaseMissing('grades', ['student_id' => 'S001', 'subject' => 'math']);

        $payload = ['q1' => 65, 'q2' => 55, 'q3' => 75, 'q4' => 0];
        $this->putJson('/api/grades/S001/math', $payload, $this->auth($teacher))
            ->assertOk()
            ->assertJsonPath('scores', [65, 55, 75, 0]);
        $this->assertDatabaseHas('messages', [
            'subject' => 'Academic Alert: S001 - Math (Q1)',
            'body' => 'Child One received a descriptive rating of Developing (Nagpapaunlad) in Math for Q1. Demonstrates emerging skills, understanding, and values; requires regular guidance, practice, and support to improve performance.',
        ]);
        $this->assertDatabaseHas('messages', [
            'subject' => 'Academic Alert: S001 - Math (Q2)',
            'body' => 'Child One received a descriptive rating of Emerging (Nagsisimula) in Math for Q2. Beginning to demonstrate basic skills, understanding, and values; requires close supervision, structured support, and targeted intervention.',
        ]);
        $this->assertDatabaseCount('messages', 2);
        Mail::assertQueued(AcademicAlertMail::class, fn (AcademicAlertMail $mail): bool => str_contains(
            $mail->alertBody,
            'descriptive rating of Developing (Nagpapaunlad)'
        ));
        Mail::assertQueued(AcademicAlertMail::class, fn (AcademicAlertMail $mail): bool => str_contains(
            $mail->alertBody,
            'descriptive rating of Emerging (Nagsisimula)'
        ));
        $this->assertStringNotContainsString('75', DB::table('messages')
            ->where('subject', 'Academic Alert: S001 - Math (Q1)')
            ->value('body'));

        Auth::forgetGuards();
        $this->putJson('/api/grades/S003/math', [
            'q1' => 88, 'q2' => 85, 'q3' => 87, 'q4' => 95,
        ], $this->auth($teacher))->assertOk();
        $this->assertDatabaseHas('grades', [
            'student_id' => 'S003',
            'subject' => 'math',
            'q1' => 88,
            'q2' => 85,
            'q3' => 87,
            'q4' => 95,
        ]);
    }

    public function test_bulk_grade_validation_and_student_scope_are_enforced(): void
    {
        $this->seedClassroom();
        $this->makeStudent('S001', 'T001', 'P001', 'Child One');
        $this->makeStudent('S002', 'T002', 'P002', 'Child Two');
        $teacher = $this->makeUser('teacher', 'T001', 'teacher@example.test');

        $this->putJson('/api/grades/bulk', [
            'S001' => ['math' => [85, 85, 85, 85]],
            'S002' => ['math' => [60, 61, 62, 63]],
        ], $this->auth($teacher))
            ->assertForbidden();

        $this->assertDatabaseMissing('grades', ['student_id' => 'S001', 'subject' => 'math']);

        Auth::forgetGuards();
        $this->putJson('/api/grades/bulk', [
            'S001' => ['math' => [80, 101, 82, 83]],
        ], $this->auth($teacher))
            ->assertUnprocessable();
    }

    public function test_client_bulk_grade_contract_saves_observations_and_separates_school_years(): void
    {
        $this->seedClassroom();
        $this->makeStudent('S001', 'T001', 'P001', 'Child One');
        DB::table('classes')->insert([
            'id' => 'C001',
            'grade' => 'Grade 1',
            'section' => 'Sampaguita',
            'teacher_id' => 'T001',
            'year' => '2025-2026',
        ]);
        DB::table('grades')->insert([
            'student_id' => 'S001',
            'subject' => 'math',
            'school_year' => '2025-2026',
            'q1' => 75,
            'q2' => 85,
            'q3' => 95,
            'q4' => 85,
        ]);
        DB::table('attendance_records')->insert([
            'student_id' => 'S001',
            'attendance_date' => '2026-03-01',
            'status' => 'Present',
            'school_year' => '2025-2026',
        ]);
        $teacher = $this->makeUser('teacher', 'T001', 'teacher@example.test');

        $this->putJson('/api/grades/bulk', [
            'grades' => ['S001' => ['math' => [85, 85, 95, 85]]],
            'observations' => ['S001' => ['math' => 'Good progress']],
        ], $this->auth($teacher))
            ->assertOk()
            ->assertExactJson(['message' => 'Grades saved.']);
        $this->assertDatabaseCount('grades', 1);
        $this->assertDatabaseHas('grades', [
            'student_id' => 'S001',
            'subject' => 'math',
            'school_year' => '2025-2026',
            'q1' => 85,
            'observation' => 'Good progress',
        ]);
        Auth::forgetGuards();

        $this->patchJson('/api/classes/school-year', ['year' => '2026-2027'], $this->auth($teacher))
            ->assertOk()
            ->assertJsonPath('year', '2026-2027');
        $this->assertSame(
            ['2025-2026', '2026-2027'],
            json_decode((string) DB::table('classes')->where('id', 'C001')->value('school_year_history'), true)
        );
        Auth::forgetGuards();

        $this->getJson('/api/grades', $this->auth($teacher))
            ->assertOk()
            ->assertJsonPath('grades', []);
        Auth::forgetGuards();

        $this->putJson('/api/grades/bulk', [
            'grades' => ['S001' => ['math' => [95, 95, 95, 95]]],
            'observations' => ['S001' => ['math' => 'New year']],
        ], $this->auth($teacher))->assertOk();
        $this->assertDatabaseCount('grades', 2);
        Auth::forgetGuards();

        $parent = $this->makeUser('parent', 'P001', 'parent@example.test');
        $this->getJson('/api/dashboard', $this->auth($parent))
            ->assertOk()
            ->assertJsonPath('children.0.schoolYear', '2026-2027')
            ->assertJsonPath('children.0.grades.math', [95, 95, 95, 95])
            ->assertJsonPath('children.0.attendance.total', 0);
    }

    public function test_attendance_is_scoped_and_replacements_keep_correct_totals(): void
    {
        $this->seedClassroom();
        $this->makeStudent('S001', 'T001', 'P001', 'Child One');
        $this->makeStudent('S002', 'T002', 'P002', 'Child Two');
        DB::table('attendance_records')->insert([
            'student_id' => 'S001',
            'attendance_date' => '2026-10-27',
            'status' => 'Absent',
        ]);
        DB::table('attendance')->where('student_id', 'S001')->update(['absent' => 1, 'total' => 1]);
        $teacher = $this->makeUser('teacher', 'T001', 'teacher@example.test');
        $headers = $this->auth($teacher);

        $this->postJson('/api/attendance/mark', [
            'date' => '2026-10-27',
            'records' => ['S001' => 'Present'],
        ], $headers)->assertOk();
        $this->assertDatabaseHas('attendance', [
            'student_id' => 'S001',
            'present' => 1,
            'absent' => 0,
            'total' => 1,
        ]);

        Auth::forgetGuards();
        $this->postJson('/api/attendance/mark', [
            'date' => '2026-10-27',
            'records' => ['S002' => 'Absent'],
        ], $headers)->assertForbidden();

        Auth::forgetGuards();
        $this->getJson('/api/attendance', $headers)
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('S001.days.2026-10-27', 'Present')
            ->assertJsonMissingPath('S002');
    }

    public function test_attendance_rejects_invalid_status_and_dates(): void
    {
        $this->seedClassroom();
        $this->makeStudent('S001', 'T001', 'P001', 'Child One');
        $teacher = $this->makeUser('teacher', 'T001', 'teacher@example.test');

        $this->postJson('/api/attendance/mark', [
            'date' => 'not-a-date',
            'records' => ['S001' => 'Excused'],
        ], $this->auth($teacher))
            ->assertUnprocessable()
            ->assertJsonStructure(['error', 'errors']);

        $this->assertDatabaseCount('attendance_records', 0);
    }

    public function test_public_teacher_registration_and_admin_approval(): void
    {
        $this->seedClassroom();
        $this->postJson('/api/pending-teachers', [
            'name' => 'New Teacher',
            'email' => 'NewTeacher@Example.Test',
            'password' => 'teacher-password',
            'grade' => 'Grade 2',
            'section' => 'Rosal',
        ])
            ->assertCreated()
            ->assertJsonStructure(['message']);

        $pending = DB::table('pending_teachers')->first();
        $this->assertSame('newteacher@example.test', $pending->email);
        $this->assertTrue(password_verify('teacher-password', $pending->password));
        $this->assertDatabaseHas('notifications', [
            'title' => 'Teacher approval needed',
            'role' => 'admin',
            'is_read' => false,
        ]);

        $admin = $this->makeUser('admin', 'A001', 'admin@example.test');
        $this->getJson('/api/notifications', $this->auth($admin))
            ->assertOk()
            ->assertJsonPath('0.title', 'Teacher approval needed')
            ->assertJsonPath('0.type', 'high');
        Auth::forgetGuards();

        $this->getJson('/api/pending-teachers', $this->auth($admin))
            ->assertOk()
            ->assertJsonMissingPath('0.password');
        Auth::forgetGuards();

        $this->postJson('/api/pending-teachers/'.$pending->id.'/approve', [], $this->auth($admin))
            ->assertOk()
            ->assertJsonStructure(['message']);
        $this->assertDatabaseHas('teachers', ['email' => 'newteacher@example.test']);
        $this->assertDatabaseHas('users', [
            'email' => 'newteacher@example.test',
            'role' => 'teacher',
        ]);
        $this->assertDatabaseHas('pending_teachers', [
            'id' => $pending->id,
            'status' => 'approved',
        ]);

        Auth::forgetGuards();
        $this->getJson('/api/pending-teachers', $this->auth($admin))
            ->assertOk()
            ->assertJsonMissing(['id' => $pending->id]);

        Auth::forgetGuards();
        $this->postJson('/api/auth/login', [
            'email' => 'NEWTEACHER@example.test',
            'password' => 'teacher-password',
        ])
            ->assertOk()
            ->assertJsonPath('user.role', 'teacher')
            ->assertJsonPath('user.teacher_id', DB::table('teachers')
                ->where('email', 'newteacher@example.test')
                ->value('id'));

        Auth::forgetGuards();
        $this->postJson('/api/pending-teachers/'.$pending->id.'/approve', [], $this->auth($admin))
            ->assertNotFound();
        $this->assertDatabaseCount('teachers', 3);
        $this->assertDatabaseCount('users', 2);
    }

    public function test_only_teachers_can_update_their_school_year(): void
    {
        $this->seedClassroom();
        $parent = $this->makeUser('parent', 'P001', 'parent@example.test');
        $unassignedTeacher = $this->makeUser('teacher', 'T099', 'unassigned@example.test');

        $this->patchJson('/api/classes/school-year', ['year' => '2026-2027'], $this->auth($parent))
            ->assertForbidden()
            ->assertExactJson(['error' => 'Only teachers can update their assigned school year.']);
        Auth::forgetGuards();
        $this->patchJson('/api/classes/school-year', ['year' => '2026-2027'], $this->auth($unassignedTeacher))
            ->assertForbidden()
            ->assertExactJson(['error' => 'No assigned class was found.']);
        $this->assertDatabaseCount('classes', 0);
    }

    private function seedClassroom(): void
    {
        DB::table('teachers')->insert([
            ['id' => 'T001', 'name' => 'Teacher One', 'email' => 'teacher1@example.test', 'grade' => 'Grade 1', 'section' => 'Sampaguita'],
            ['id' => 'T002', 'name' => 'Teacher Two', 'email' => 'teacher2@example.test', 'grade' => 'Grade 2', 'section' => 'Rosal'],
        ]);
        DB::table('parents')->insert([
            ['id' => 'P001', 'name' => 'Parent One', 'email' => 'parent1@example.test'],
            ['id' => 'P002', 'name' => 'Parent Two', 'email' => 'parent2@example.test'],
        ]);
    }

    private function makeStudent(string $id, string $teacherId, string $parentId, string $name): void
    {
        DB::table('students')->insert([
            'id' => $id,
            'name' => $name,
            'grade' => $teacherId === 'T001' ? 'Grade 1' : 'Grade 2',
            'section' => $teacherId === 'T001' ? 'Sampaguita' : 'Rosal',
            'gender' => 'F',
            'parent_id' => $parentId,
            'teacher_id' => $teacherId,
            'contact' => '09170000000',
            'status' => 'active',
        ]);
        DB::table('attendance')->insert(['student_id' => $id]);
    }

    private function makeUser(string $role, string $linkedId, string $email): User
    {
        return User::factory()->create([
            'role' => $role,
            'linked_id' => $linkedId,
            'email' => $email,
            'password' => 'password123',
        ]);
    }

    private function auth(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }

    private function latestStudentId(): string
    {
        return (string) DB::table('students')->orderByDesc('id')->value('id');
    }
}
