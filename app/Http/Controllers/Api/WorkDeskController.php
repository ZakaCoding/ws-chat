<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\WorkDeskIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WorkDeskController extends Controller
{
    public function join(Request $request, WorkDeskIdentity $identities): JsonResponse
    {
        $request->validate(['name' => ['required', 'string', 'max:100']]);
        $rawName = $request->string('name')->toString();
        $name = preg_replace('/ +/u', ' ', trim($rawName));

        if ($name === null || preg_match('/\pC/u', $rawName) === 1 || Str::length($name) < 2 || Str::length($name) > 24
            || preg_match('/\A[\pL\pM\pN][\pL\pM\pN .\'_\-]*\z/uD', $name) !== 1) {
            throw ValidationException::withMessages(['name' => 'Use 2–24 letters, numbers, spaces, or simple punctuation.']);
        }

        return response()->json(['data' => $identities->issue($name)], 201);
    }
}
