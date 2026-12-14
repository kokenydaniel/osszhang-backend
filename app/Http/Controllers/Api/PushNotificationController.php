<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PushNotifications\PushNotificationException;
use App\Services\PushNotifications\PushNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PushNotificationController extends Controller
{
    public function __construct(
        private readonly PushNotificationService $push,
    ) {}

    public function config(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->push->configFor($request->user()),
        ]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'budget' => ['sometimes', 'boolean'],
            'utilities' => ['sometimes', 'boolean'],
            'meters' => ['sometimes', 'boolean'],
            'debts' => ['sometimes', 'boolean'],
            'insurance' => ['sometimes', 'boolean'],
        ]);

        return response()->json([
            'data' => [
                'preferences' => $this->push->updatePreferences($request->user(), $validated),
            ],
        ]);
    }

    public function storeSubscription(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'string', 'max:1024', 'url', 'starts_with:https://'],
            'keys' => ['required', 'array'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'content_encoding' => ['nullable', 'string', 'in:aesgcm,aes128gcm'],
            'user_agent' => ['nullable', 'string', 'max:512'],
        ]);

        return response()->json([
            'data' => $this->push->subscribe(
                $request->user(),
                $validated['endpoint'],
                $validated['keys']['p256dh'],
                $validated['keys']['auth'],
                $validated['content_encoding'] ?? null,
                $validated['user_agent'] ?? $request->userAgent(),
            ),
        ]);
    }

    public function destroySubscription(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'string', 'max:1024'],
        ]);

        return response()->json([
            'data' => $this->push->unsubscribe($request->user(), $validated['endpoint']),
        ]);
    }

    public function test(Request $request): JsonResponse
    {
        try {
            $result = $this->push->sendTest($request->user());
        } catch (PushNotificationException $e) {
            // Curated, user-facing Hungarian messages only.
            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->errorCode,
            ], $e->httpStatus);
        } catch (\Throwable $e) {
            Log::error('Push test failed', [
                'user_id' => $request->user()?->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'A tesztértesítést nem sikerült elküldeni. Próbáld újra később.',
                'code' => 'push_send_failed',
            ], 502);
        }

        return response()->json(['data' => $result]);
    }
}
