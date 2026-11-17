<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendPushNotification;
use App\Services\StudentAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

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
        $messages = $query->orderBy('id')->get();

        return response()->json($messages->map(function (object $message): array {
            $record = (array) $message;
            $record['read'] = (bool) $record['is_read'];
            $imagePath = $record['image_path'] ?? null;
            $record['has_attachment'] = ! empty($imagePath);
            $record['attachment_name'] = $record['attachment_name'] ?? null;
            $record['attachment_mime'] = $record['attachment_mime'] ?? null;
            $record['image_url'] = $imagePath
                ? URL::temporarySignedRoute('messages.image', now()->addDays(7), ['message' => $record['id']])
                : null;
            unset($record['is_read']);
            unset($record['image_path']);

            return $record;
        }));
    }

    public function recipients(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->role === 'admin') {
            $allUsers = DB::table('users')
                ->where('id', '<>', $user->id)
                ->orderBy('name')
                ->get(['role', 'linked_id as id', 'name']);

            return response()->json($allUsers);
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

    public function store(Request $request, StudentAccess $students): JsonResponse
    {
        $data = $request->validate([
            'toRole' => ['required', Rule::in(['teacher', 'parent', 'admin'])],
            'toId' => ['required', 'string', 'max:20'],
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['nullable', 'string', 'required_without_all:attachment,image'],
            'attachment' => ['sometimes', 'nullable', 'file', 'max:4096'],
            'image' => ['sometimes', 'nullable', 'image', 'mimes:jpeg,jpg,png,gif,webp', 'max:5120'],
            'studentId' => ['sometimes', 'nullable', 'string', 'exists:students,id'],
            'thread' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
        $attachment = $request->file('attachment') ?? $request->file('image');
        $attachmentName = $attachment ? $this->safeAttachmentName($attachment->getClientOriginalName()) : null;
        $attachmentMime = $attachment?->getMimeType();
        if ($attachment && ! $this->isSupportedAttachment($attachment, $attachmentMime)) {
            throw ValidationException::withMessages([
                'attachment' => 'Supported attachments are images, PDF, Word, Excel, PowerPoint, or text files.',
            ]);
        }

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

        $id = DB::table('messages')->insertGetId([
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
            'image_path' => null,
            'attachment_name' => null,
            'attachment_mime' => null,
        ]);
        $attachmentPath = $attachment?->storeAs("message-attachments/{$id}", $attachmentName, 'local');
        if ($attachment && ! $attachmentPath) {
            DB::table('messages')->where('id', $id)->delete();
            abort(500, 'The attachment could not be stored.');
        }
        if ($attachmentPath) {
            $updated = DB::table('messages')->where('id', $id)->update([
                'image_path' => $attachmentPath,
                'attachment_name' => $attachmentName,
                'attachment_mime' => $attachmentMime,
            ]);
            if (! $updated) {
                Storage::disk('local')->delete($attachmentPath);
                DB::table('messages')->where('id', $id)->delete();
                abort(500, 'The attachment metadata could not be saved.');
            }
        }

        DB::table('device_tokens')
            ->where('user_id', $recipient->id)
            ->pluck('id')
            ->each(fn ($deviceId) => SendPushNotification::dispatch(
                (int) $deviceId,
                $user->name,
                mb_strimwidth($data['body'] ?? 'Image attachment', 0, 180, '…')
            )->afterCommit());

        return response()->json([
            'id' => $id,
            'image_url' => $attachmentPath
                ? URL::temporarySignedRoute('messages.image', now()->addDays(7), ['message' => $id])
                : null,
            'has_attachment' => (bool) $attachmentPath,
            'attachment_name' => $attachmentName,
            'attachment_mime' => $attachmentMime,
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
            ->first(['image_path']);
        abort_if(! $record, 404, 'Message not found or you are not its sender.');
        $body = $data['body'] ?? '';
        abort_if(trim($body) === '' && ! $record->image_path, 422, 'A message or attachment is required.');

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

    public function showAttachment(Request $request, string $message): BinaryFileResponse
    {
        $user = $request->user();
        $record = DB::table('messages')
            ->where('id', $message)
            ->first(['from_role', 'from_id', 'to_role', 'to_id', 'image_path', 'attachment_name', 'attachment_mime']);
        abort_if(! $record, 404, 'Message not found.');
        $isSender = $record->from_role === $user->role && $record->from_id === $user->linked_id;
        $isRecipient = $record->to_role === $user->role && $record->to_id === $user->linked_id;
        abort_unless($isSender || $isRecipient, 403, 'Not allowed.');

        return $this->attachmentResponse($record, 'private, no-store');
    }

    public function showImage(string $message): BinaryFileResponse
    {
        $record = DB::table('messages')
            ->where('id', $message)
            ->first(['image_path', 'attachment_name', 'attachment_mime']);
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

    private function attachmentResponse(object $record, string $cacheControl): BinaryFileResponse
    {
        abort_if(! $record->image_path, 404, 'Message has no attachment.');
        abort_unless(Storage::disk('local')->exists($record->image_path), 404, 'Attachment not found.');

        $mime = $record->attachment_mime ?: Storage::disk('local')->mimeType($record->image_path) ?: 'application/octet-stream';
        $filename = $this->safeAttachmentName($record->attachment_name ?: basename($record->image_path));
        $disposition = str_starts_with($mime, 'image/') ? 'inline' : 'attachment';

        return response()->file(Storage::disk('local')->path($record->image_path), [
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

    private function isSupportedAttachment(UploadedFile $file, ?string $mime): bool
    {
        $allowedTypes = [
            'jpg' => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png' => ['image/png'],
            'gif' => ['image/gif'],
            'webp' => ['image/webp'],
            'pdf' => ['application/pdf'],
            'doc' => ['application/msword', 'application/x-ole-storage'],
            'docx' => [
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/zip',
                'application/x-zip',
                'application/x-zip-compressed',
            ],
            'xls' => ['application/vnd.ms-excel', 'application/x-ole-storage'],
            'xlsx' => [
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/zip',
                'application/x-zip',
                'application/x-zip-compressed',
            ],
            'ppt' => ['application/vnd.ms-powerpoint', 'application/x-ole-storage'],
            'pptx' => [
                'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                'application/zip',
                'application/x-zip',
                'application/x-zip-compressed',
            ],
            'txt' => ['text/plain'],
        ];
        $extension = strtolower($file->getClientOriginalExtension());

        return isset($allowedTypes[$extension]) && in_array($mime, $allowedTypes[$extension], true);
    }
}
