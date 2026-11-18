<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendPushNotification;
use App\Services\StudentAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class MessageController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'after' => ['sometimes', 'integer', 'min:0'],
        ]);
        $query = DB::table('messages')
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
        $query->select([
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
            'image_path',
            'attachment_name',
            'attachment_mime',
        ])->selectRaw('CASE WHEN attachment_data IS NOT NULL THEN 1 ELSE 0 END AS has_attachment_data');
        $messages = $query->orderBy('id')->get();

        return response()->json($messages->map(function (object $message): array {
            $record = (array) $message;
            $record['read'] = (bool) $record['is_read'];
            $imagePath = $record['image_path'] ?? null;
            $hasAttachment = ! empty($imagePath) || ! empty($record['has_attachment_data']);
            $record['has_attachment'] = $hasAttachment;
            $record['attachment_name'] = $record['attachment_name'] ?? null;
            $record['attachment_mime'] = $record['attachment_mime'] ?? null;
            $isImage = str_starts_with((string) $record['attachment_mime'], 'image/');
            $record['image_url'] = $hasAttachment && $isImage
                ? URL::temporarySignedRoute('messages.image', now()->addDays(7), ['message' => $record['id']])
                : null;
            unset($record['is_read']);
            unset($record['image_path']);
            unset($record['has_attachment_data']);

            return $record;
        }));
    }

    public function recipients(Request $request): JsonResponse
    {
        $user = $request->user();
        if (in_array($user->role, ['admin', 'teacher'], true)) {
            $allUsers = DB::table('users')
                ->where('id', '<>', $user->id)
                ->whereIn('role', ['admin', 'teacher', 'parent'])
                ->whereNotNull('linked_id')
                ->where('linked_id', '<>', '')
                ->where(function ($query): void {
                    $query->where('role', 'admin')
                        ->orWhere(function ($teachers): void {
                            $teachers->where('role', 'teacher')
                                ->whereIn('linked_id', DB::table('teachers')->select('id')->where('status', 'active'));
                        })
                        ->orWhere(function ($parents): void {
                            $parents->where('role', 'parent')
                                ->whereIn('linked_id', DB::table('parents')->select('id'));
                        });
                })
                ->orderBy('name')
                ->get(['role', 'linked_id as id', 'name']);

            return response()->json($allUsers);
        }
        if ($user->role !== 'parent') {
            return response()->json([]);
        }

        $related = DB::table('students as s')
            ->join('users as u', 'u.linked_id', '=', 's.teacher_id')
            ->where('s.parent_id', $user->linked_id)
            ->where('u.role', 'teacher')
            ->whereNotNull('u.linked_id')
            ->where('u.linked_id', '<>', '')
            ->distinct()
            ->orderBy('u.name')
            ->get(['u.role', 'u.linked_id as id', 'u.name']);

        return response()->json($related);
    }

    public function store(Request $request, StudentAccess $students): JsonResponse
    {
        $data = $request->validate([
            'toRole' => ['required', Rule::in(['teacher', 'parent', 'admin'])],
            'toId' => ['required', 'string', 'max:20'],
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string'],
            'attachment' => ['prohibited'],
            'image' => ['prohibited'],
            'studentId' => ['sometimes', 'nullable', 'string', 'exists:students,id'],
            'thread' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        $user = $request->user();
        abort_unless(in_array($user->role, ['admin', 'teacher', 'parent'], true), 403, 'Not allowed.');
        if ($data['toId'] === 'all') {
            abort_unless($user->role === 'admin', 403, 'Only administrators can message a recipient group.');
            abort_unless(in_array($data['toRole'], ['teacher', 'parent'], true), 422, 'Invalid recipient group.');
            abort_if(! empty($data['studentId']), 422, 'Group messages cannot be linked to one student.');

            $recipients = DB::table('users as u')
                ->where('u.role', $data['toRole'])
                ->whereNotNull('u.linked_id')
                ->where('u.linked_id', '<>', '')
                ->when($data['toRole'] === 'teacher', function ($query): void {
                    $query->join('teachers as t', 't.id', '=', 'u.linked_id')->where('t.status', 'active');
                }, function ($query): void {
                    $query->join('parents as p', 'p.id', '=', 'u.linked_id');
                })
                ->get(['u.id', 'u.linked_id']);
            abort_if($recipients->isEmpty(), 422, 'No active recipients are available for this group.');

            $ids = DB::transaction(function () use ($data, $user, $recipients): array {
                $ids = [];
                foreach ($recipients as $recipient) {
                    $id = DB::table('messages')->insertGetId([
                        'from_role' => $user->role,
                        'from_id' => $user->linked_id,
                        'from_name' => $user->name,
                        'to_role' => $data['toRole'],
                        'to_id' => $recipient->linked_id,
                        'subject' => $data['subject'],
                        'body' => $data['body'],
                        'date' => now()->toDateString(),
                        'time' => now()->format('h:i A'),
                        'is_read' => false,
                        'student_id' => null,
                        'thread_id' => $data['thread'] ?? null,
                        'image_path' => null,
                        'attachment_name' => null,
                        'attachment_mime' => null,
                        'attachment_data' => null,
                    ]);
                    $ids[] = $id;

                    DB::table('device_tokens')
                        ->where('user_id', $recipient->id)
                        ->pluck('id')
                        ->each(fn ($deviceId) => SendPushNotification::dispatch(
                            (int) $deviceId,
                            $user->name,
                            mb_strimwidth($data['body'], 0, 180, '…')
                        )->afterCommit());
                }

                return $ids;
            });

            return response()->json([
                'ids' => $ids,
                'recipient_count' => count($ids),
                'message' => 'Message sent to '.$recipients->count().' '.($data['toRole'] === 'teacher' ? 'teachers.' : 'parents.'),
                'delivery' => 'in_app',
            ], 201);
        }

        $recipient = DB::table('users')
            ->where('role', $data['toRole'])
            ->where('linked_id', $data['toId'])
            ->first(['id']);
        abort_if(! $recipient, 404, 'Recipient not found.');
        if ($user->role === 'admin' && $data['toRole'] === 'teacher') {
            abort_unless(
                DB::table('teachers')->where('id', $data['toId'])->where('status', 'active')->exists(),
                404,
                'Active teacher not found.'
            );
        }
        if ($user->role === 'admin' && $data['toRole'] === 'parent') {
            abort_unless(DB::table('parents')->where('id', $data['toId'])->exists(), 404, 'Parent not found.');
        }

        abort_if($user->role === $data['toRole'] && $user->linked_id === $data['toId'], 403, 'You cannot message yourself.');
        if ($user->role === 'parent') {
            abort_unless(in_array($data['toRole'], ['admin', 'teacher'], true), 403, 'Not allowed.');
        }
        if (! empty($data['studentId'])) {
            abort_unless($students->canAccess($user, $data['studentId']), 403, 'Not allowed.');
        }
        if ($user->role === 'teacher' && $data['toRole'] === 'parent' && ! empty($data['studentId'])) {
            abort_unless(
                DB::table('students')
                    ->where('id', $data['studentId'])
                    ->where('parent_id', $data['toId'])
                    ->exists(),
                403,
                'The selected student is not linked to this parent.'
            );
        }
        if ($user->role === 'parent' && $data['toRole'] === 'teacher') {
            $teacherStudents = DB::table('students')
                ->where('parent_id', $user->linked_id)
                ->where('teacher_id', $data['toId']);
            $hasConversation = DB::table('messages')
                ->where(function ($query) use ($user, $data): void {
                    $query->where(function ($sent) use ($user, $data): void {
                        $sent->where('from_role', 'parent')
                            ->where('from_id', $user->linked_id)
                            ->where('to_role', 'teacher')
                            ->where('to_id', $data['toId']);
                    })->orWhere(function ($received) use ($user, $data): void {
                        $received->where('from_role', 'teacher')
                            ->where('from_id', $data['toId'])
                            ->where('to_role', 'parent')
                            ->where('to_id', $user->linked_id);
                    });
                })
                ->exists();
            abort_unless(
                $teacherStudents->exists() || $hasConversation,
                403,
                'You can only message your child’s teacher or reply to an existing conversation.'
            );
            if (! empty($data['studentId'])) {
                abort_unless(
                    $teacherStudents->where('id', $data['studentId'])->exists(),
                    403,
                    'The selected student is not assigned to this teacher.'
                );
            }
        }

        $id = DB::table('messages')->insertGetId([
            'from_role' => $user->role,
            'from_id' => $user->linked_id,
            'from_name' => $user->name,
            'to_role' => $data['toRole'],
            'to_id' => $data['toId'],
            'subject' => $data['subject'],
            'body' => $data['body'],
            'date' => now()->toDateString(),
            'time' => now()->format('h:i A'),
            'is_read' => false,
            'student_id' => $data['studentId'] ?? null,
            'thread_id' => $data['thread'] ?? null,
            'image_path' => null,
            'attachment_name' => null,
            'attachment_mime' => null,
            'attachment_data' => null,
        ]);

        DB::table('device_tokens')
            ->where('user_id', $recipient->id)
            ->pluck('id')
            ->each(fn ($deviceId) => SendPushNotification::dispatch(
                (int) $deviceId,
                $user->name,
                mb_strimwidth($data['body'], 0, 180, '…')
            )->afterCommit());

        return response()->json([
            'id' => $id,
            'image_url' => null,
            'has_attachment' => false,
            'attachment_name' => null,
            'attachment_mime' => null,
            'message' => 'Message sent.',
            'delivery' => 'in_app',
        ], 201);
    }

    public function update(Request $request, string $message): JsonResponse
    {
        $data = $request->validate([
            'body' => ['present', 'nullable', 'string'],
        ]);
        $user = $request->user();
        $record = DB::table('messages')
            ->where('id', $message)
            ->where('from_role', $user->role)
            ->where('from_id', $user->linked_id)
            ->first(['image_path', 'attachment_data']);
        abort_if(! $record, 404, 'Message not found or you are not its sender.');
        $body = $data['body'] ?? '';
        abort_if(
            trim($body) === '' && ! $record->image_path && $record->attachment_data === null,
            422,
            'A message or attachment is required.'
        );

        DB::table('messages')
            ->where('id', $message)
            ->where('from_role', $user->role)
            ->where('from_id', $user->linked_id)
            ->update(['body' => $body]);

        return response()->json(['message' => 'Message updated.']);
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

    public function showAttachment(Request $request, string $message): Response
    {
        $user = $request->user();
        $record = DB::table('messages')
            ->where('id', $message)
            ->first(['from_role', 'from_id', 'to_role', 'to_id', 'image_path', 'attachment_name', 'attachment_mime', 'attachment_data']);
        abort_if(! $record, 404, 'Message not found.');
        $isSender = $record->from_role === $user->role && $record->from_id === $user->linked_id;
        $isRecipient = $record->to_role === $user->role && $record->to_id === $user->linked_id;
        abort_unless($isSender || $isRecipient, 403, 'Not allowed.');

        return $this->attachmentResponse($record, 'private, no-store');
    }

    public function showImage(string $message): Response
    {
        $record = DB::table('messages')
            ->where('id', $message)
            ->first(['image_path', 'attachment_name', 'attachment_mime', 'attachment_data']);
        abort_if(! $record, 404, 'Message not found.');

        return $this->attachmentResponse($record, 'private, max-age=3600');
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
            ->first(['id', 'image_path']);
        abort_if(! $record && ! DB::table('messages')->where('id', $message)->exists(), 404, 'Message not found.');
        abort_if(! $record, 403, 'Not allowed.');

        if ($record->image_path && Storage::disk('local')->exists($record->image_path)) {
            abort_unless(Storage::disk('local')->delete($record->image_path), 500, 'The image could not be deleted.');
        }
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
        $messages = DB::table('messages')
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
            ->get(['id', 'image_path']);

        foreach ($messages as $message) {
            if ($message->image_path && Storage::disk('local')->exists($message->image_path)) {
                abort_unless(
                    Storage::disk('local')->delete($message->image_path),
                    500,
                    'A conversation attachment could not be deleted.'
                );
            }
        }

        if ($messages->isNotEmpty()) {
            DB::table('messages')->whereIn('id', $messages->pluck('id'))->delete();
        }

        return response()->json([
            'message' => 'Conversation deleted.',
            'deleted' => $messages->count(),
        ]);
    }

    private function attachmentResponse(object $record, string $cacheControl): Response
    {
        if ($record->attachment_data !== null) {
            $contents = base64_decode($record->attachment_data, true);
            abort_if($contents === false, 500, 'Attachment data is invalid.');
            $mime = $record->attachment_mime ?: 'application/octet-stream';
            $filename = $this->safeAttachmentName($record->attachment_name ?: 'attachment');
        } else {
            abort_if(! $record->image_path, 404, 'Message has no attachment.');
            abort_unless(Storage::disk('local')->exists($record->image_path), 404, 'Attachment not found.');
            $contents = Storage::disk('local')->get($record->image_path);
            $mime = $record->attachment_mime ?: Storage::disk('local')->mimeType($record->image_path) ?: 'application/octet-stream';
            $filename = $this->safeAttachmentName($record->attachment_name ?: basename($record->image_path));
        }
        $disposition = str_starts_with($mime, 'image/') ? 'inline' : 'attachment';

        return response($contents, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $cacheControl,
        ]);
    }

    private function safeAttachmentName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\r\n"\\\\]/', '_', $name) ?? 'attachment';

        return mb_strimwidth($name !== '' ? $name : 'attachment', 0, 255, '');
    }

}
