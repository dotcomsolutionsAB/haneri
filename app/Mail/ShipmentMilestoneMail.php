<?php

namespace App\Mail;

use App\Models\OrderModel;
use App\services\OrderAccessService;
use App\Models\OrderShipment;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ShipmentMilestoneMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $siteName;
    public string $frontendUrl;
    public string $orderUrl;
    public string $supportEmail;
    public string $headline;
    public string $intro;

    /**
     * @param  array<int, array{awb:string,url:string}>  $awbs
     */
    public function __construct(
        public User $user,
        public OrderModel $order,
        public OrderShipment $shipment,
        public string $milestone,
        public string $carrierStatus,
        public ?string $location,
        public ?string $scannedAt,
        public array $awbs,
    ) {
        $this->siteName = (string) env('APP_NAME', 'Haneri');
        $this->frontendUrl = OrderAccessService::frontendUrl();
        $this->orderUrl = app(OrderAccessService::class)->urlFor($user, $order);
        $this->supportEmail = (string) env('MAIL_SUPPORT_EMAIL', env('MAIL_FROM_ADDRESS', 'info@haneri.in'));
        [$this->headline, $this->intro] = self::copy($milestone);
    }

    public function subjectLine(): string
    {
        return match ($this->milestone) {
            'dispatched' => 'Your Haneri order is on its way!',
            'out_for_delivery' => 'Your Haneri order is out for delivery today!',
            'delivered' => 'Your Haneri order has been delivered!',
            'returned' => 'Important update regarding your Haneri order',
            default => 'Delivery update for your Haneri order',
        };
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine());
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.shipment_milestone',
        );
    }

    /**
     * @return array{0:string,1:string}
     */
    public static function copy(string $milestone): array
    {
        return match ($milestone) {
            'dispatched' => [
                'Your Haneri order has been dispatched!',
                'Track your shipment using the link below.',
            ],
            'out_for_delivery' => [
                'Your Haneri order is out for delivery today!',
                'Please ensure someone is available to receive your order.',
            ],
            'delivered' => [
                'Your Haneri order has been successfully delivered.',
                'Thank you for making Haneri a part of your home. Enjoy a new experience of everyday comfort!',
            ],
            'returned' => [
                'Your Haneri shipment is being returned to our warehouse.',
                'Please contact our customer support team for further assistance.',
            ],
            default => [
                'A delivery attempt was unsuccessful',
                'The courier could not complete this delivery and will try again.',
            ],
        };
    }
}
