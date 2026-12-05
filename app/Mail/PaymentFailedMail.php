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

class PaymentFailedMail extends Mailable
{
    use Queueable, SerializesModels;

    public OrderModel $order;
    public User $user;
    public string $siteName;
    public string $frontendUrl;
    public string $orderUrl;
    public string $supportEmail;

    public function __construct(OrderModel $order, User $user)
    {
        $this->order = $order;
        $this->user = $user;
        $this->siteName = (string) config('app.name', 'Haneri');
        $this->frontendUrl = OrderAccessService::frontendUrl();
        $this->orderUrl = app(OrderAccessService::class)->urlFor($user, $order);
        $this->supportEmail = (string) (env('MAIL_SUPPORT_EMAIL') ?: env('MAIL_FROM_ADDRESS') ?: config('mail.from.address', 'info@haneri.com'));
    }

    public function subjectLine(): string
    {
        return 'Payment Could Not Be Completed - Order #' . $this->order->id;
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
            view: 'emails.payment_failed',
            with: [
                'order' => $this->order,
                'user' => $this->user,
                'siteName' => $this->siteName,
                'frontendUrl' => $this->frontendUrl,
                'orderUrl' => $this->orderUrl,
                'supportEmail' => $this->supportEmail,
            ],
        );
    }
}
