<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StudentAccess;
use App\Services\UserNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MessageController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'after' => ['sometimes', 'integer', 'min:0'],
        ]);
        $query = DB::table('messages')
            ->select([
                'id',
                'from_role',
                'from_id',
                'from_name',
                'to_role',
                'to_id',
                'subject',
                'body',
                'date',
                'time',
                'is_read',
                'student_id',
                'thread_id',
                'attachment_name',
                'attachment_mime',
            ])
            ->where(function ($query) use ($user): void {
                $query->where(function ($sent) use ($user): void {
                    $sent->where('from_role', $user->role)->where('from_id', $user->linked_id);
                })->orWhere(function ($received) use ($user): void {
                    $received->where('to_role', $user->role)->where('to_id', $user->linked_id);
                });
            });
        if (isset($validated['after'])) {
            $query->where('id', '>', $validated['after']);
        }
        $messages = $query->orderBy('id')->get();

        return response()->json($messages->map(function (object $message): array {
            $record = (array) $message;
            $record['read'] = (bool) $record['is_read'];
            $record['has_attachment'] = ! empty($record['attachment_name']);
            $record['image_url'] = str_starts_with((string) ($record['attachment_mime'] ?? ''), 'image/')
                ? URL::temporarySignedRoute('messages.image', now()->addDays(7), ['message' => $record['id']])
                : null;
            unset($record['is_read']);
            unset($record['attachment_data']);

            return $record;
        }));
    }

    public function recipients(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->role === 'admin') {
            $recipients = DB::table('users')
                ->where('id', '<>', $user->id)
                ->orderBy('name')
                ->get(['role', 'linked_id as id', 'name']);

            return response()->json($recipients);
        }

        $admins = DB::table('users')
            ->where('role', 'admin')
            ->select('role', 'linked_id as id', 'name');

        if ($user->role === 'teacher') {
            $related = DB::table('users as u')
                ->join('students as s', 's.parent_id', '=', 'u.linked_id')
                ->where('u.role', 'parent')
                ->where('s.teacher_id', $user->linked_id)
                ->select('u.role', 'u.linked_id as id', 'u.name');
        } elseif ($user->role === 'parent') {
            $related = DB::table('users as u')
                ->join('students as s', 's.teacher_id', '=', 'u.linked_id')
                ->where('u.role', 'teacher')
                ->where('s.parent_id', $user->linked_id)
                ->select('u.role', 'u.linked_id as id', 'u.name');
        } else {
            return response()->json([]);
        }

        return response()->json($admins->union($related)->orderBy('name')->get());
    }

    public function store(
        Request $request,
        StudentAccess $students,
        UserNotificationService $notifications,
    ): JsonResponse {
        $data = $request->validate([
            'toRole' => ['required', Rule::in(['teacher', 'parent', 'admin'])],
            'toId' => ['required', 'string', 'max:20'],
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['nullable', 'string', 'required_without_all:image,attachment'],
            'image' => ['sometimes', 'nullable', 'file', 'mimes:jpeg,jpg,png,gif,webp,pdf,doc,docx,xls,xlsx,ppt,pptx,txt', 'max:4096'],
            'attachment' => ['sometimes', 'nullable', 'file', 'mimes:jpeg,jpg,png,gif,webp,pdf,doc,docx,xls,xlsx,ppt,pptx,txt', 'max:4096'],
            'studentId' => ['sometimes', 'nullable', 'string', 'exists:students,id'],
            'thread' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
        $recipient = DB::table('users')
            ->where('role', $data['toRole'])
            ->where('linked_id', $data['toId'])
            ->first(['id']);
        abort_if(! $recipient, 404, 'Recipient not found.');

        $user = $request->user();
        if (! empty($data['studentId'])) {
            abort_unless($students->canAccess($user, $data['studentId']), 403, 'Not allowed.');
        }
        if ($user->role === 'teacher' && $data['toRole'] === 'parent') {
            $parentStudents = DB::table('students')
                ->where('parent_id', $data['toId'])
                ->where('teacher_id', $user->linked_id);
            abort_unless($parentStudents->exists(), 403, 'You can only message parents of your students.');
            if (! empty($data['studentId'])) {
                abort_unless(
                    $parentStudents->where('id', $data['studentId'])->exists(),
                    403,
                    'The selected student is not linked to this parent.'
                );
            }
        }
        if ($user->role === 'parent' && $data['toRole'] === 'teacher') {
            $teacherStudents = DB::table('students')
                ->where('parent_id', $user->linked_id)
                ->where('teacher_id', $data['toId']);
            abort_unless($teacherStudents->exists(), 403, 'You can only message your child’s teacher.');
            if (! empty($data['studentId'])) {
                abort_unless(
                    $teacherStudents->where('id', $data['studentId'])->exists(),
                    403,
                    'The selected student is not assigned to this teacher.'
                );
            }
        }

        $attachment = $request->file('attachment') ?? $request->file('image');
        $attachmentData = $attachment ? file_get_contents($attachment->getPathname()) : null;
        abort_if($attachment && $attachmentData === false, 500, 'The attachment could not be read.');
        $attachmentName = $attachment?->getClientOriginalName();
        $attachmentMime = $attachment?->getMimeType();
        $id = DB::transaction(function () use ($data, $attachmentData, $attachmentName, $attachmentMime, $recipient, $user, $notifications): int {
            $messageId = DB::table('messages')->insertGetId([
                'from_role' => $user->role,
                'from_id' => $user->linked_id,
                'from_name' => $user->name,
                'to_role' => $data['toRole'],
                'to_id' => $data['toId'],
                'subject' => $data['subject'],
                'body' => $data['body'] ?? '',
                'date' => now()->toDateString(),
                'time' => now()->format('h:i A'),
                'is_read' => false,
                'student_id' => $data['studentId'] ?? null,
                'thread_id' => $data['thread'] ?? null,
                'attachment_data' => $attachmentData,
                'attachment_name' => $attachmentName,
                'attachment_mime' => $attachmentMime,
            ]);
            $notifications->notifyUsers(
                [$recipient->id],
                'New message from '.$user->name,
                'Subject: '.$data['subject']
            );

            return (int) $messageId;
        });

        return response()->json([
            'id' => $id,
            'has_attachment' => $attachmentData !== null,
            'attachment_name' => $attachmentName,
            'attachment_mime' => $attachmentMime,
            'image_url' => str_starts_with((string) $attachmentMime, 'image/')
                ? URL::temporarySignedRoute('messages.image', now()->addDays(7), ['message' => $id])
                : null,
            'message' => 'Message sent.',
            'delivery' => 'in_app',
        ], 201);
    }

    public function markRead(Request $request, string $message): JsonResponse
    {
        $user = $request->user();
        $record = DB::table('messages')
            ->where('id', $message)
            ->where(function ($query) use ($user): void {
                $query->where(function ($sent) use ($user): void {
                    $sent->where('from_role', $user->role)->where('from_id', $user->linked_id);
                })->orWhere(function ($received) use ($user): void {
                    $received->where('to_role', $user->role)->where('to_id', $user->linked_id);
                });
            })
            ->exists();
        abort_if(! $record && ! DB::table('messages')->where('id', $message)->exists(), 404, 'Message not found.');
        abort_if(! $record, 403, 'Not allowed.');

        DB::table('messages')->where('id', $message)->update(['is_read' => true]);

        return response()->json(['message' => 'Marked as read.']);
    }

    public function showImage(string $message): Response
    {
        $record = DB::table('messages')->where('id', $message)->first(['attachment_data', 'attachment_mime']);
        abort_if(
            ! $record || ! is_string($record->attachment_data)
                || ! str_starts_with((string) $record->attachment_mime, 'image/'),
            404,
            'Image not found.'
        );

        return response($record->attachment_data, 200, [
            'Content-Type' => $record->attachment_mime,
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function downloadAttachment(Request $request, string $message): StreamedResponse
    {
        $user = $request->user();
        $record = DB::table('messages')
            ->where('id', $message)
            ->where(function ($query) use ($user): void {
                $query->where(function ($sent) use ($user): void {
                    $sent->where('from_role', $user->role)->where('from_id', $user->linked_id);
                })->orWhere(function ($received) use ($user): void {
                    $received->where('to_role', $user->role)->where('to_id', $user->linked_id);
                });
            })
            ->first(['attachment_data', 'attachment_name', 'attachment_mime']);
        abort_if(! $record || ! is_string($record->attachment_data), 404, 'Attachment not found.');

        return response()->streamDownload(
            static function () use ($record): void {
                echo $record->attachment_data;
            },
            $record->attachment_name ?: 'attachment',
            [
                'Content-Type' => $record->attachment_mime ?: 'application/octet-stream',
                'Cache-Control' => 'private, max-age=3600',
                'X-Content-Type-Options' => 'nosniff',
            ]
        );
    }

    public function update(Request $request, string $message): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
        ]);
        $user = $request->user();
        $record = DB::table('messages')
            ->where('id', $message)
            ->first(['from_role', 'from_id']);
        abort_if(! $record, 404, 'Message not found.');
        abort_unless(
            $record->from_role === $user->role && (string) $record->from_id === (string) $user->linked_id,
            403,
            'Only the sender can edit this message.'
        );

        DB::table('messages')->where('id', $message)->update(['body' => $data['body']]);

        return response()->json(['message' => 'Message updated.']);
    }

    public function destroy(Request $request, string $message): JsonResponse
    {
        $user = $request->user();
        $record = DB::table('messages')
            ->where('id', $message)
            ->where(function ($query) use ($user): void {
                $query->where(function ($sent) use ($user): void {
                    $sent->where('from_role', $user->role)->where('from_id', $user->linked_id);
                })->orWhere(function ($received) use ($user): void {
                    $received->where('to_role', $user->role)->where('to_id', $user->linked_id);
                });
            })
            ->first(['id']);
        abort_if(! $record && ! DB::table('messages')->where('id', $message)->exists(), 404, 'Message not found.');
        abort_if(! $record, 403, 'Not allowed.');

        DB::table('messages')->where('id', $message)->delete();

        return response()->json(['message' => 'Message deleted.']);
    }

    public function destroyConversation(Request $request): JsonResponse
    {
        $data = $request->validate([
            'partnerRole' => ['required', Rule::in(['admin', 'teacher', 'parent'])],
            'partnerId' => ['required', 'string', 'max:20'],
        ]);
        $user = $request->user();
        $deleted = DB::table('messages')
            ->where(function ($query) use ($user, $data): void {
                $query->where(function ($sent) use ($user, $data): void {
                    $sent->where('from_role', $user->role)
                        ->where('from_id', $user->linked_id)
                        ->where('to_role', $data['partnerRole'])
                        ->where('to_id', $data['partnerId']);
                })->orWhere(function ($received) use ($user, $data): void {
                    $received->where('from_role', $data['partnerRole'])
                        ->where('from_id', $data['partnerId'])
                        ->where('to_role', $user->role)
                        ->where('to_id', $user->linked_id);
                });
            })
            ->delete();

        return response()->json([
            'message' => 'Conversation deleted.',
            'deleted' => $deleted,
        ]);
    }
}
