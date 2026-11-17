<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MeController extends Controller
{
    public function show(Request $request, AuthController $auth): JsonResponse
    {
        return response()->json($auth->userPayload($request->user()));
    }

    public function update(Request $request, AuthController $auth): JsonResponse
    {
        $user = $request->user();
        $emailRules = [
            'sometimes',
            'required',
            'string',
            'email',
            'max:150',
            Rule::unique('users', 'email')->ignore($user->id),
        ];
        if ($user->role === 'teacher') {
            $emailRules[] = Rule::unique('teachers', 'email')->ignore($user->linked_id, 'id');
        } elseif ($user->role === 'parent') {
            $emailRules[] = Rule::unique('parents', 'email')->ignore($user->linked_id, 'id');
        }
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'email' => $emailRules,
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'avatar' => ['sometimes', 'nullable', 'string', 'max:100000'],
            'school' => ['sometimes', 'nullable', 'string', 'max:150'],
            'password' => ['sometimes', 'required', 'string', 'min:8', 'max:255'],
        ]);

        if ($data === []) {
            throw ValidationException::withMessages([
                'body' => ['At least one profile field must be provided.'],
            ]);
        }

        DB::transaction(function () use ($user, $data): void {
            if (array_key_exists('password', $data)) {
                $data['password'] = Hash::make($data['password']);
            }

            $user->fill($data)->save();
            $linkedChanges = array_intersect_key($data, array_flip(['name', 'email', 'phone']));

            if ($user->role === 'teacher' && $linkedChanges !== []) {
                DB::table('teachers')->where('id', $user->linked_id)->update($linkedChanges);
            } elseif ($user->role === 'parent' && $linkedChanges !== []) {
                DB::table('parents')->where('id', $user->linked_id)->update($linkedChanges);
                $studentChanges = [];
                if (array_key_exists('name', $linkedChanges)) {
                    $studentChanges['parent_name'] = $linkedChanges['name'];
                }
                if (array_key_exists('email', $linkedChanges)) {
                    $studentChanges['parent_email'] = $linkedChanges['email'];
                }
                if ($studentChanges !== []) {
                    DB::table('students')->where('parent_id', $user->linked_id)->update($studentChanges);
                }
            }
        });

        return response()->json($auth->userPayload($user->refresh()));
    }
}
