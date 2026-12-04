<?php

namespace App\services;

use App\Mail\InstallationSupportMail;
use App\Models\EmailLog;
use App\Models\OrderModel;
use App\Models\OrderShipment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * "Installation & Support" follow-up, sent 5 hours after a shipment is delivered.
 * Recorded in milestones_sent so each shipment gets it once.
 */
class InstallationSupportService
{
    public const MILESTONE = 'installation';

    public const DELAY_HOURS = 5;

    /**
     * Only shipments delivered within this window are eligible. Older deliveries
     * (including history from before this feature existed) never get a late follow-up.
     */
    public const MAX_AGE_HOURS = 24;

    /**
     * @return int number of shipments that received the follow-up
     */
    public function sendDue(): int
    {
        $sent = 0;

        OrderShipment::query()
            ->whereNotNull('delivered_at')
            ->where('delivered_at', '<=', now()->subHours(self::DELAY_HOURS))
            ->where('delivered_at', '>=', now()->subHours(self::MAX_AGE_HOURS))
            ->whereNotIn('status', ['cancelled', 'returned'])
            ->orderBy('id')
            ->chunkById(100, function ($shipments) use (&$sent) {
                foreach ($shipments as $shipment) {
                    if ($this->sendFor($shipment)) {
                        $sent++;
                    }
                }
            });

        return $sent;
    }

    public function sendFor(OrderShipment $shipment): bool
    {
        $didSend = false;

        DB::transaction(function () use ($shipment, &$didSend) {
            $locked = OrderShipment::query()->lockForUpdate()->find($shipment->id);
            if (! $locked || $locked->delivered_at === null) {
                return;
            }

            $sent = is_array($locked->milestones_sent) ? array_values($locked->milestones_sent) : [];
            if (in_array(self::MILESTONE, $sent, true)) {
                return;
            }

            $order = OrderModel::query()->with('user')->find($locked->order_id);
            if (! $order || in_array((string) $order->status, ['cancelled', 'refunded'], true)) {
                return;
            }

            $user = $order->user;
            $email = $user?->email ?: $locked->customer_email;
            $mobile = (string) ($user?->mobile ?: $locked->customer_phone);
            $customerName = (string) ($user?->name ?: $locked->customer_name ?: 'Customer');
            $productName = trim((string) $locked->products_description) ?: 'your Haneri fan';

            if ($user && $email) {
                $mail = new InstallationSupportMail($user, $order, $productName);
                try {
                    Mail::to($email)->send($mail);
                    EmailLog::record($email, $mail::class, 'sent', [
                        'recipient_user_id' => $user->id,
                        'subject' => $mail->subjectLine(),
                        'metadata' => ['order_id' => $order->id, 'milestone' => self::MILESTONE],
                    ]);
                } catch (\Throwable $e) {
                    EmailLog::record($email, $mail::class, 'failed', [
                        'recipient_user_id' => $user->id,
                        'subject' => $mail->subjectLine(),
                        'error_message' => $e->getMessage(),
                        'metadata' => ['order_id' => $order->id, 'milestone' => self::MILESTONE],
                    ]);
                    Log::error('Installation support email failed', [
                        'shipment_id' => $locked->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            } else {
                Log::warning('Installation support has no customer email', ['shipment_id' => $locked->id]);
            }

            if ($mobile !== '') {
                WhatsAppService::sendInstallationSupport(
                    $mobile,
                    $customerName,
                    (string) $order->id,
                    WhatsAppService::orderProducts($order)
                );
            }

            $sent[] = self::MILESTONE;
            $locked->milestones_sent = array_values(array_unique($sent));
            $locked->save();
            $didSend = true;
        });

        return $didSend;
    }
}
