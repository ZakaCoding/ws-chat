<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ConversationResource;
use App\Models\Conversation;
use App\Services\ConversationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConversationController extends Controller
{
    public function store(Request $request, ConversationService $conversations): JsonResponse
    {
        $request->validate([
            'ai' => ['sometimes', 'boolean'],
        ]);

        $result = $conversations->createForGuest($request->boolean('ai'));
        $conversation = $result['conversation'];

        return response()->json([
            'data' => [
                'id' => $conversation->id,
                'token' => $result['token'],
                'status' => $conversation->status->value,
                'ai_enabled' => $conversation->ai_enabled,
                'ai_active' => $conversation->isAiActive(),
                'created_at' => $conversation->created_at->toISOString(),
            ],
        ], 201);
    }

    public function show(Conversation $conversation): ConversationResource
    {
        $conversation->load([
            'messages' => fn ($query) => $query
                ->with('participant')
                ->orderBy('created_at')
                ->orderBy('id'),
        ]);

        return new ConversationResource($conversation);
    }
}
