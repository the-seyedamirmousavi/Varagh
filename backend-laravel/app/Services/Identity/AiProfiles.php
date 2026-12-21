<?php

namespace App\Services\Identity;

use App\Models\User;
use App\Services\Activity\SocialService;
use App\Services\AuditService;
use App\Services\Catalog\BookReviewService;
use App\Services\Voices\VoiceCommunityService;
use Illuminate\Support\Str;

final class AiProfiles
{
    public function configure(string $admin, array $input): array
    {
        $data = validator($input, [
            'profileId' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:40'],
            'bio' => ['required', 'string', 'max:400'],
            'skill' => ['required', 'in:book_context'],
            'avatar' => ['nullable', 'string', 'max:180000'],
        ])->validate();
        $actor = User::whereKey($data['profileId'])->where('enabled', true)->where('is_ai', true)->firstOrFail();
        if (isset($data['avatar'])) {
            $image = base64_decode($data['avatar'], true);
            abort_if($image === false || $image === '', 422, 'Invalid avatar');
            $file = tmpfile();
            abort_if($file === false, 500);
            try {
                fwrite($file, $image);
                fflush($file);
                $upload = new \Illuminate\Http\UploadedFile(stream_get_meta_data($file)['uri'], 'avatar.jpg', null, null, true);
                app(UserService::class)->saveAvatar($actor->id, $upload);
            } finally {
                fclose($file);
            }
        }
        $actor->display_name = trim($data['name']);
        $actor->bio = trim($data['bio']);
        $actor->ai_skill = $data['skill'];
        $actor->save();
        app(AuditService::class)->admin($admin, 'AI_PROFILE_CONFIGURED', 'User', $actor->id, $actor->ai_skill);
        return ['username' => $actor->username, 'name' => $actor->display_name, 'skill' => $actor->ai_skill];
    }

    public function create(string $admin, array $input): User
    {
        $data = validator($input, [
            'username' => ['required', 'regex:/^[a-zA-Z][a-zA-Z0-9_]{2,19}$/D', 'unique:users,username'],
            'name' => ['required', 'string', 'max:40'],
            'bio' => ['nullable', 'string', 'max:400'],
        ])->validate();
        $user = User::create([
            'username' => strtolower($data['username']),
            'display_name' => trim($data['name']),
            'bio' => trim($data['bio'] ?? ''),
            'email' => Str::uuid().'@ai.invalid',
            'password_hash' => null,
            'roles' => 'USER', 'is_public' => true, 'enabled' => true, 'is_ai' => true,
        ]);
        app(AuditService::class)->admin($admin, 'AI_PROFILE_CREATED', 'User', $user->id, 'Labeled AI profile');
        return $user;
    }

    public function act(string $admin, array $input): array
    {
        $data = validator($input, [
            'profileId' => ['required', 'uuid'],
            'action' => ['required', 'in:follow,book_review,book_note,voice_comment,voice_replies'],
            'targetId' => ['required', 'uuid'],
            'body' => ['nullable', 'string', 'max:1000'],
            'stars' => ['required_if:action,book_review', 'nullable', 'integer', 'min:1', 'max:5'],
            'parentId' => ['nullable', 'uuid'],
        ])->validate();
        $actor = User::whereKey($data['profileId'])->where('enabled', true)->where('is_ai', true)->first();
        abort_unless($actor, 404);
        abort_if($data['action'] === 'book_note' && $actor->ai_skill !== 'book_context', 403);
        $body = trim($data['body'] ?? '');
        $target = $data['targetId'];
        $result = match ($data['action']) {
            'follow' => $this->follow($actor->id, $target),
            'book_review' => app(BookReviewService::class)->save($actor->id, $target, (int) $data['stars'], $body),
            'book_note' => app(BookReviewService::class)->saveAiNote($actor, $target, $body),
            'voice_comment' => app(VoiceCommunityService::class)->comment($actor->id, $target, $body, $data['stars'] ?? null, $data['parentId'] ?? null),
            'voice_replies' => ['comments' => app(VoiceCommunityService::class)->comments($target, $actor->id)],
        };
        app(AuditService::class)->admin($admin, 'AI_PROFILE_ACTION', 'User', $actor->id, $data['action'].' '.$target);
        return $result;
    }

    private function follow(string $actor, string $target): array
    {
        app(SocialService::class)->follow($actor, $target);
        return ['followed' => true];
    }
}
