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

class ReadyForDispatchMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $siteName;
    public string $frontendUrl;
    public string $orderUrl;
    public string $supportEmail;

    /**
     * @param  array<int, array{awb:string,url:string}>  $awbs
     */
    public function __construct(
        public User $user,
        public OrderModel $order,
        public string $courier,
        public array $awbs,
    ) {
        $this->siteName = (string) config('app.name', 'Haneri');
        $this->frontendUrl = OrderAccessService::frontendUrl();
        $this->orderUrl = app(OrderAccessService::class)->urlFor($user, $order);
        $this->supportEmail = (string) (env('MAIL_SUPPORT_EMAIL') ?: env('MAIL_FROM_ADDRESS') ?: config('mail.from.address', 'info@haneri.in'));
    }

    public function subjectLine(): string
    {
        return 'Your Haneri order is ready for dispatch!';
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine());
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.ready_for_dispatch',
            with: [
                'user' => $this->user,
                'order' => $this->order,
                'courier' => $this->courier,
                'awbs' => $this->awbs,
                'siteName' => $this->siteName,
                'frontendUrl' => $this->frontendUrl,
                'orderUrl' => $this->orderUrl,
                'supportEmail' => $this->supportEmail,
            ],
        );
    }
}
