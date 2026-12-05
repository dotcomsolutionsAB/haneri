<?php

namespace App\services;

use App\Models\OrderAccessLink;
use App\Models\OrderModel;
use App\Models\User;
use Illuminate\Support\Str;

class OrderAccessService
{
    public const EXPIRE_DAYS = 30;

    public static function frontendUrl(): string
    {
        return rtrim((string) config('app.frontend_url', env('APP_FRONTEND_URL', 'https://haneri.com')), '/');
    }

    /**
     * Create a one-order access token (used by email and WhatsApp CTA buttons).
     */
    public function tokenFor(User $user, OrderModel $order): string
    {
        return OrderAccessLink::create([
            'token' => Str::random(40),
            'user_id' => $user->id,
            'order_id' => $order->id,
            'expires_at' => now()->addDays(self::EXPIRE_DAYS),
        ])->token;
    }

    /**
     * Signed storefront URL that logs the customer in and opens this order.
     */
    public function urlFor(User $user, OrderModel $order): string
    {
        return self::frontendUrl() . '/orders/access?token=' . $this->tokenFor($user, $order);
    }

    /**
     * Exchange a magic-link token for a Sanctum session for the order owner.
     *
     * @return array{status:int, body:array<string, mixed>}
     */
    public function redeem(string $token): array
    {
        $token = trim($token);
        if ($token === '' || strlen($token) > 80) {
            return $this->fail(422, 'Invalid access link.');
        }

        $link = OrderAccessLink::where('token', $token)->first();
        if (! $link) {
            return $this->fail(404, 'This order link is invalid or has already expired.');
        }

        if ($link->expires_at === null || $link->expires_at->isPast()) {
            return $this->fail(410, 'This order link has expired. Please sign in to view your order.');
        }

        $order = OrderModel::find($link->order_id);
        $user = User::find($link->user_id);
        if (! $order || ! $user || (int) $order->user_id !== (int) $user->id) {
            return $this->fail(404, 'This order link is invalid or has already expired.');
        }

        $link->forceFill(['last_used_at' => now()])->save();

        $plain = $user->createToken('orderAccess')->plainTextToken;

        return [
            'status' => 200,
            'body' => [
                'success' => true,
                'message' => 'Signed in. Opening your order.',
                'data' => [
                    'token' => $plain,
                    'order_id' => (int) $order->id,
                    'user' => [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'mobile' => $user->mobile,
                        'role' => $user->role,
                        'selected_type' => $user->selected_type,
                        'gstin' => $user->gstin,
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array{status:int, body:array<string, mixed>}
     */
    private function fail(int $status, string $message): array
    {
        return [
            'status' => $status,
            'body' => [
                'success' => false,
                'message' => $message,
            ],
        ];
    }
}
