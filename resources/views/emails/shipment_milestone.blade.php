@extends('emails.layout')

@section('documentTitle', $headline . ' - Order #' . $order->id)

@section('title', $headline)

@section('subtitle')
Order #{{ $order->id }} • {{ $shipment->courier ?: 'Courier' }}
@endsection

@section('content')
<h2 style="color:#005D5A; margin-top:0;">Hello {{ $user->name }},</h2>
<p>{{ $intro }}</p>

@php
    $orderUrl = $orderUrl ?? ($frontendUrl . '/orders/' . $order->id);
    $ctaLabel = match ($milestone) {
        'delivered' => 'View Order',
        'returned' => 'Contact Support',
        default => 'Track Your Order',
    };
    $ctaUrl = match ($milestone) {
        'delivered' => $orderUrl,
        'returned' => 'mailto:' . $supportEmail,
        default => $awbs[0]['url'] ?? $orderUrl,
    };
@endphp

<div style="background-color:#dff2f0; border-left:4px solid #005D5A; padding:15px; margin:20px 0;">
    <p style="margin:0 0 6px 0;"><strong>Order:</strong> #{{ $order->id }}</p>
    @if (filled($shipment->products_description))
        <p style="margin:0 0 6px 0;"><strong>Product:</strong> {{ $shipment->products_description }}</p>
    @endif
    <p style="margin:0 0 6px 0;"><strong>Courier:</strong> {{ $shipment->courier ?: 'Courier' }}</p>
    <p style="margin:0 0 6px 0;"><strong>Status:</strong> {{ $carrierStatus }}</p>
    @if ($location)
        <p style="margin:0 0 6px 0;"><strong>Location:</strong> {{ $location }}</p>
    @endif
    @if ($scannedAt)
        <p style="margin:0;"><strong>Update time:</strong> {{ $scannedAt }}</p>
    @endif
</div>

<p style="margin:0 0 8px 0;"><strong>Tracking</strong></p>
@foreach ($awbs as $row)
    <p style="margin:0 0 8px 0;">
        <a href="{{ $row['url'] }}" style="color:#005D5A;">{{ $row['awb'] }}</a>
    </p>
@endforeach

<p style="margin:24px 0;">
    <a href="{{ $ctaUrl }}"
       style="display:inline-block; background-color:#CA5D27; color:#ffffff; text-decoration:none; padding:10px 20px; border-radius:6px; font-weight:600;">
        {{ $ctaLabel }}
    </a>
</p>

<p>If you have any questions, reach us at
    <a href="mailto:{{ $supportEmail }}" style="color:#005D5A;">{{ $supportEmail }}</a>.
</p>
@endsection
