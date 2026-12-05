<?php

namespace App\Mail;

use App\Models\OrderModel;
use App\services\OrderAccessService;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderRefundedMail extends Mailable
{
    use Queueable, SerializesModels;

    public OrderModel $order;
    public User $user;
    public string $siteName;
    public string $frontendUrl;
    public string $orderUrl;
    public string $supportEmail;
    public float $refundAmount;
    public ?string $refundReference;

    /**
     * Amount and reference default to what the order recorded from the Razorpay refund.
     */
    public function __construct(OrderModel $order, User $user, ?float $amount = null, ?string $reference = null)
    {
        $this->order = $order;
        $this->user = $user;
        $this->siteName = (string) config('app.name', 'Haneri');
        $this->frontendUrl = OrderAccessService::frontendUrl();
        $this->orderUrl = app(OrderAccessService::class)->urlFor($user, $order);
        $this->supportEmail = (string) (env('MAIL_SUPPORT_EMAIL') ?: env('MAIL_FROM_ADDRESS') ?: config('mail.from.address', 'info@haneri.com'));
        $this->refundAmount = $amount ?? (float) ($order->refund_amount ?? $order->total_amount);
        $this->refundReference = $reference ?? ($order->razorpay_refund_id ?: null);
    }

    public function subjectLine(): string
    {
        return 'Your Haneri refund has been processed';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->subjectLine(),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.order_refunded',
            with: [
                'order' => $this->order,
                'user' => $this->user,
                'refundAmount' => $this->refundAmount,
                'refundReference' => $this->refundReference,
                'siteName' => $this->siteName,
                'frontendUrl' => $this->frontendUrl,
                'orderUrl' => $this->orderUrl,
                'supportEmail' => $this->supportEmail,
            ],
        );
    }
}
