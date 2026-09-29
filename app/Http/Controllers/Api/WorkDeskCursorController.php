<?php

namespace App\Http\Controllers\Api;

use App\Events\WorkDeskCursorMoved;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WorkDeskCursorController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $coordinates = $request->validate([
            'active' => ['required', 'boolean'],
            'x' => ['required_if:active,true', 'numeric', 'between:0,1'],
            'y' => ['required_if:active,true', 'numeric', 'between:0,1'],
        ]);
        $identity = $request->attributes->get('work_desk_identity');

        WorkDeskCursorMoved::dispatch(
            $identity['id'],
            (bool) $coordinates['active'] ? round((float) $coordinates['x'], 4) : null,
            (bool) $coordinates['active'] ? round((float) $coordinates['y'], 4) : null,
        );

        return response()->json(null, 202);
    }
}
