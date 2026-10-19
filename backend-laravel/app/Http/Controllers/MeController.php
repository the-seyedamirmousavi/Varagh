<?php

namespace App\Http\Controllers;

use App\Services\Identity\UserService;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MeController extends Controller
{
    public function __construct(private readonly UserService $users)
    {
    }

    public function me(): JsonResponse
    {
        return response()->json($this->users->me(CurrentUser::requireId()));
    }

    /** Partially update the profile (only sent fields change). */
    public function patch(Request $request): JsonResponse
    {
        return response()->json($this->users->patch(CurrentUser::requireId(), $request->json()->all()));
    }

    /** Upload a profile picture (JPEG/PNG, max 2 MB). */
    public function avatar(Request $request): JsonResponse
    {
        return response()->json(['avatarUrl' => $this->users->saveAvatar(CurrentUser::requireId(), $request->file('avatar'))]);
    }

    /** Avatar of a public profile. */
    public function publicAvatar(string $id): BinaryFileResponse
    {
        $file = $this->users->publicAvatar(\App\Support\Util::uuid($id));
        $response = new BinaryFileResponse($file['path'], 200, ['Content-Type' => 'image/jpeg'], true, null, false, false);
        $response->setLastModified($file['lastModified']);
        $response->headers->set('Cache-Control', 'public, max-age=3600');

        return $response;
    }
}
